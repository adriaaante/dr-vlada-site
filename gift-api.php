<?php
/* ============================================================
   API истории подарочных сертификатов (studio.html).
   Единственный серверный файл на статическом сайте — работает на
   PHP хостинга reg.ru. Хранит историю в gift-data/history.json
   (папка закрыта .htaccess, создаётся автоматически; в deploy
   она в исключениях rsync и при выкатке не стирается).

   Запросы: POST JSON {pin, action, ...}
     action=list          → вся история
     action=save, item:{} → добавить/обновить запись (по номеру k)
     action=delete, k     → удалить запись
   Ответ: {ok:true, list:[...]} | {ok:false, error:'...'}

   Контент сайта (вкладки «Портфолио» и «Цены» в студии) — отдельно,
   в site-data/ (папка ПУБЛИЧНАЯ: сайт читает site-data/content.json,
   фото работ лежат в site-data/portfolio/; в deploy она тоже в
   исключениях rsync):
     action=content                       → текущий content
     action=services_save, sections:[...] → весь прайс страницы «Услуги»
                                            (разделы → группы → услуги)
     action=case_save, slug, data:{}, photo?:'data:image/jpeg;base64,…'
                                          → добавить/изменить работу
     action=case_delete, slug             → удалить свою работу / сбросить
                                            правки встроенной
   Ответ: {ok:true, content:{prices:{}, services:{sections:[]}, cases:{}}}
   (prices — цены от прежней версии студии; services их заменяет)

   Авторизация — пин студии (сравнивается sha256-хэш).
   ============================================================ */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

const PIN_HASH = '0983eba8d11c9f8e900b3e878ce3cd152842a56b47f910ae04f863b90898dc03';
const MAX_ITEMS = 300;

$dir  = __DIR__ . '/gift-data';
$file = $dir . '/history.json';

function out($data) {
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    out(['ok' => false, 'error' => 'method']);
}

$req = json_decode(file_get_contents('php://input'), true);
if (!is_array($req)) {
    out(['ok' => false, 'error' => 'bad_request']);
}
if (!hash_equals(PIN_HASH, hash('sha256', (string)($req['pin'] ?? '')))) {
    out(['ok' => false, 'error' => 'auth']);
}

/* хранилище: папка закрывается от прямого доступа из браузера */
if (!is_dir($dir)) {
    if (!mkdir($dir, 0755, true)) {
        out(['ok' => false, 'error' => 'storage']);
    }
}
if (!is_file($dir . '/.htaccess')) {
    file_put_contents($dir . '/.htaccess',
        "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n" .
        "<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
}

if (in_array($req['action'] ?? '', ['content', 'services_save', 'case_save', 'case_delete'], true)) {
    handleContent($req);
}

/* ================= Контент сайта: портфолио и цены ================= */
function handleContent($req) {
    $dir = __DIR__ . '/site-data';
    $photoDir = $dir . '/portfolio';
    if (!is_dir($photoDir) && !mkdir($photoDir, 0755, true)) {
        out(['ok' => false, 'error' => 'storage']);
    }
    /* папка публичная (картинки и JSON), но исполнять в ней ничего нельзя */
    if (!is_file($dir . '/.htaccess')) {
        file_put_contents($dir . '/.htaccess',
            "Options -Indexes\n" .
            "<FilesMatch \"\\.(php|phtml|phar|pl|py|cgi|sh)$\">\n" .
            "  <IfModule mod_authz_core.c>\n  Require all denied\n  </IfModule>\n" .
            "  <IfModule !mod_authz_core.c>\n  Deny from all\n  </IfModule>\n" .
            "</FilesMatch>\n");
    }
    $file = $dir . '/content.json';
    $fp = fopen($file, 'c+');
    if (!$fp || !flock($fp, LOCK_EX)) out(['ok' => false, 'error' => 'storage']);
    $c = json_decode(stream_get_contents($fp) ?: '', true);
    if (!is_array($c)) $c = [];
    if (!isset($c['prices']) || !is_array($c['prices'])) $c['prices'] = [];
    if (!isset($c['cases'])  || !is_array($c['cases']))  $c['cases']  = [];
    if (!$c['prices']) $c['prices'] = new stdClass();   /* {} в JSON, не [] */
    $cases = (array)$c['cases'];

    $action = $req['action'];
    $slug = (string)($req['slug'] ?? '');
    $slugOk = (bool)preg_match('/^[a-z0-9][a-z0-9-]{0,59}$/', $slug);

    if ($action === 'services_save') {
        $sections = cleanServices($req['sections'] ?? null);
        if ($sections === null) out(['ok' => false, 'error' => 'bad_item']);
        $c['services'] = ['sections' => $sections, 'ts' => (int)round(microtime(true) * 1000)];
        $c['prices'] = new stdClass();   /* старые точечные цены больше не нужны */
    } elseif ($action === 'case_save') {
        if (!$slugOk) out(['ok' => false, 'error' => 'bad_slug']);
        $old = $cases[$slug] ?? [];
        $item = cleanCase($req['data'] ?? [], $old);
        if (!$item) out(['ok' => false, 'error' => 'bad_item']);
        $photo = (string)($req['photo'] ?? '');
        if ($photo !== '') {
            if (!preg_match('#^data:image/jpeg;base64,#', $photo)) out(['ok' => false, 'error' => 'bad_photo']);
            $bin = base64_decode(substr($photo, strpos($photo, ',') + 1), true);
            if ($bin === false || strlen($bin) > 6 * 1024 * 1024) out(['ok' => false, 'error' => 'bad_photo']);
            $info = @getimagesizefromstring($bin);
            if (!$info || $info[2] !== IMAGETYPE_JPEG) out(['ok' => false, 'error' => 'bad_photo']);
            /* имя с меткой времени — замена фото не застревает в кэше браузера */
            $name = $slug . '-' . time() . '.jpg';
            if (file_put_contents($photoDir . '/' . $name, $bin) === false) out(['ok' => false, 'error' => 'storage']);
            removeOwnPhoto($old['image'] ?? '', $dir);
            $item['image'] = 'site-data/portfolio/' . $name;
        }
        if (!empty($item['custom']) && empty($item['image'])) out(['ok' => false, 'error' => 'no_photo']);
        $cases[$slug] = $item;
    } elseif ($action === 'case_delete') {
        if (!$slugOk) out(['ok' => false, 'error' => 'bad_slug']);
        removeOwnPhoto($cases[$slug]['image'] ?? '', $dir);
        unset($cases[$slug]);
    }
    $c['cases'] = $cases ?: new stdClass();

    if ($action !== 'content') {
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        fflush($fp);
    }
    flock($fp, LOCK_UN);
    fclose($fp);
    out(['ok' => true, 'content' => $c]);
}

/* прайс: только нужные поля, ограничения на длину и количество */
function cleanServices($list) {
    if (!is_array($list) || count($list) > 40) return null;
    $t = function ($v, $max) { return mb_substr(trim((string)$v), 0, $max); };
    $num = function ($v) { $n = (int)$v; return ($n > 0 && $n < 10000000) ? $n : 0; };
    $anchor = function ($v) { $v = (string)$v; return preg_match('/^[a-z0-9-]{1,40}$/', $v) ? $v : ''; };
    $out = [];
    $seen = [];
    foreach ($list as $s) {
        if (!is_array($s)) return null;
        $id = (string)($s['id'] ?? '');
        if (!preg_match('/^[a-z][a-z0-9-]{0,39}$/', $id) || isset($seen[$id])) return null;
        $seen[$id] = 1;
        $title = $t($s['title'] ?? '', 120);
        if ($title === '') return null;
        $groups = [];
        foreach (array_slice((array)($s['groups'] ?? []), 0, 30) as $g) {
            if (!is_array($g)) continue;
            $rows = [];
            foreach (array_slice((array)($g['rows'] ?? []), 0, 80) as $r) {
                if (!is_array($r)) continue;
                $name = $t($r['name'] ?? '', 200);
                if ($name === '') continue;
                $rows[] = ['name' => $name, 'sub' => $t($r['sub'] ?? '', 300),
                           'price' => $num($r['price'] ?? 0), 'anchor' => $anchor($r['anchor'] ?? '')];
            }
            if ($rows) $groups[] = ['title' => $t($g['title'] ?? '', 120), 'anchor' => $anchor($g['anchor'] ?? ''), 'rows' => $rows];
        }
        $out[] = [
            'id' => $id, 'custom' => !empty($s['custom']), 'hidden' => !empty($s['hidden']),
            'block' => ($s['block'] ?? '') === 'peels' ? 'peels' : 'injection',
            'title' => $title, 'sub' => $t($s['sub'] ?? '', 200), 'desc' => $t($s['desc'] ?? '', 1000),
            'from' => $num($s['from'] ?? 0), 'unit' => $t($s['unit'] ?? '', 30),
            'groups' => $groups,
        ];
    }
    return $out;
}

/* фото удаляем только из site-data/portfolio — встроенные из assets не трогаем */
function removeOwnPhoto($img, $dir) {
    if (preg_match('#^site-data/portfolio/([a-z0-9-]+\.jpg)$#', (string)$img, $m)) {
        @unlink($dir . '/portfolio/' . $m[1]);
    }
}

function cleanCase($x, $old) {
    if (!is_array($x)) return null;
    $t = function ($v, $max) { return mb_substr(trim((string)$v), 0, $max); };
    $cats = ['lips' => 'Губы', 'face' => 'Лицо', 'botox' => 'Ботулинотерапия', 'lipo' => 'Липолитики'];
    $item = [
        'custom'   => !empty($x['custom']) || !empty($old['custom']),
        'hidden'   => !empty($x['hidden']),
        'featured' => !empty($x['featured']),
        'ts'       => (int)($old['ts'] ?? round(microtime(true) * 1000)),
    ];
    if (isset($old['image'])) $item['image'] = $old['image'];
    foreach (['title' => 160, 'summary' => 500, 'duration' => 80] as $k => $max) {
        if (isset($x[$k])) $item[$k] = $t($x[$k], $max);
    }
    if (isset($x['category']) && isset($cats[$x['category']])) {
        $item['category'] = $x['category'];
        $item['categoryLabel'] = $cats[$x['category']];
    }
    if (isset($x['layout'])) $item['layout'] = $x['layout'] === 'tb' ? 'tb' : 'lr';
    if (isset($x['details']) && is_array($x['details'])) {
        $d = [];
        foreach (['problem', 'solution', 'materials', 'result'] as $k) {
            $d[$k] = $t($x['details'][$k] ?? '', 800);
        }
        $item['details'] = $d;
    }
    if ($item['custom'] && (empty($item['title']) || empty($item['category']))) return null;
    return $item;
}

/* запись только нужных полей — ничего лишнего в хранилище не попадает */
function cleanItem($x) {
    if (!is_array($x)) return null;
    $k = trim((string)($x['k'] ?? ''));
    if ($k === '' || mb_strlen($k) > 40) return null;
    return [
        'k'   => $k,
        'n'   => mb_substr(trim((string)($x['n'] ?? '')), 0, 120),
        'a'   => max(0, (int)($x['a'] ?? 0)),
        't'   => preg_replace('/[^a-z0-9]/', '', (string)($x['t'] ?? '')) ?: 'universal',
        'e'   => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($x['e'] ?? '')) ? $x['e'] : '',
        'url' => mb_substr((string)($x['url'] ?? ''), 0, 2000),
        'ts'  => (int)($x['ts'] ?? round(microtime(true) * 1000)),
    ];
}

$fp = fopen($file, 'c+');
if (!$fp || !flock($fp, LOCK_EX)) {
    out(['ok' => false, 'error' => 'storage']);
}
$list = json_decode(stream_get_contents($fp) ?: '', true);
if (!is_array($list)) $list = [];

$action = (string)($req['action'] ?? 'list');

if ($action === 'save') {
    $item = cleanItem($req['item'] ?? null);
    if (!$item) out(['ok' => false, 'error' => 'bad_item']);
    $list = array_values(array_filter($list, fn($x) => ($x['k'] ?? '') !== $item['k']));
    array_unshift($list, $item);
    if (count($list) > MAX_ITEMS) $list = array_slice($list, 0, MAX_ITEMS);
} elseif ($action === 'delete') {
    $k = (string)($req['k'] ?? '');
    $list = array_values(array_filter($list, fn($x) => ($x['k'] ?? '') !== $k));
} elseif ($action !== 'list') {
    out(['ok' => false, 'error' => 'bad_action']);
}

if ($action !== 'list') {
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($list, JSON_UNESCAPED_UNICODE));
    fflush($fp);
}
flock($fp, LOCK_UN);
fclose($fp);

out(['ok' => true, 'list' => $list]);
