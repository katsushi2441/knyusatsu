<?php
/**
 * Kurage 入札情報ナビ（knyusatsu）— MCP サーバー（手元の PC に置くブリッジ・1ファイル・依存ライブラリなし・2026-12-05）。
 *
 * サーバーに置いた knyusatsu.php の AI の窓口（?api=mcp）を、HTTPS 越しに Claude Code / Claude Desktop / Codex などの AI につなぐ。
 * AI ができるのは、画面と同じ入札公告の検索（キーワード・都道府県・分類・公告日）、発注機関の一覧、データの範囲を見ることだけ。
 * データを書き換える口は無い。呼び出しはサーバーの knyusatsu_data/api_log.jsonl に残る（日時・AI の名前・件数だけ）。
 *
 * サーバー側の準備: knyusatsu_data/config.php に合言葉を入れる（ファイルが無い・空なら窓口は閉じている）
 *   <?php define('KNY_API_TOKEN', '（php -r "echo bin2hex(random_bytes(32));" で作った文字列）');
 *
 * 手元の PC での登録（Claude Code）:
 *   claude mcp add knyusatsu \
 *     -e KNY_URL=https://example.co.jp/knyusatsu.php \
 *     -e KNY_TOKEN=（サーバーに入れた合言葉） \
 *     -- php /path/to/knyusatsu_mcp.php
 *
 * AI の名前を記録に残すとき: KNY_AGENT=Claude
 * プロトコル: MCP stdio transport（JSON-RPC 2.0・1行1メッセージ）。
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$URL = (getenv('KNY_URL') ? getenv('KNY_URL') : '');
$TOKEN = (getenv('KNY_TOKEN') ? getenv('KNY_TOKEN') : '');
$AGENT = (getenv('KNY_AGENT') ? getenv('KNY_AGENT') : 'AI');

if ($URL === '' || $TOKEN === '') {
    fwrite(STDERR, "KNY_URL と KNY_TOKEN を環境変数で渡してください。\n例: claude mcp add knyusatsu -e KNY_URL=https://example.co.jp/knyusatsu.php -e KNY_TOKEN=xxxx -- php " . __FILE__ . "\n");
    exit(1);
}
if (stripos($URL, 'https://') !== 0 && stripos($URL, 'http://127.0.0.1') !== 0 && stripos($URL, 'http://localhost') !== 0) {
    fwrite(STDERR, "KNY_URL は https:// で指定してください（合言葉が平文で流れるため）。\n");
    exit(1);
}

function kny_bridge_api($cmd, $args)
{
    $ch = curl_init($GLOBALS['URL'] . (strpos($GLOBALS['URL'], '?') === false ? '?' : '&') . 'api=mcp');
    curl_setopt_array($ch, array(
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(array('cmd' => $cmd, 'args' => $args ? $args : new stdClass(), 'agent' => $GLOBALS['AGENT']), JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => array('Content-Type: application/json', 'X-KNY-Token: ' . $GLOBALS['TOKEN']),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false,
    ));
    $body = curl_exec($ch); $err = curl_error($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($body === false) { return array(false, 'サーバーにつながりません: ' . $err); }
    $j = json_decode((string)$body, true);
    if (!is_array($j)) { return array(false, 'API の応答が JSON ではありません（HTTP ' . $code . '）。KNY_URL が knyusatsu.php を指しているか、knyusatsu_data/config.php に KNY_API_TOKEN があるかを確かめてください。'); }
    if (empty($j['ok'])) { return array(false, isset($j['error']) ? (string)$j['error'] : 'エラー（HTTP ' . $code . '）'); }
    return array(true, json_encode($j['result'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
}

function kny_schema_($props, $req = array()) { return array('type' => 'object', 'properties' => $props ? $props : new stdClass(), 'required' => $req); }
$TOOLS = array(
    array('name' => 'nyusatsu_search', 'description' => '国・自治体・独立行政法人の入札公告（官公需情報ポータルサイトのデータ・直近120日）を新しい順に探す。キーワード（案件名・発注機関・説明文）・都道府県・分類（工事／役務／物品）・公告日・発注機関で絞る。案件名・発注機関・公告日・分類・入札の方式・説明・元の公告のURL。',
        'inputSchema' => kny_schema_(array('keyword' => array('type' => 'string', 'description' => 'キーワード（空白で区切るとすべてを含むもの）'), 'pref' => array('type' => 'string', 'description' => '都道府県（愛知県 か 23）'),
            'category' => array('type' => 'string', 'enum' => array('工事', '役務', '物品')), 'since' => array('type' => 'string', 'description' => 'この日以降の公告（YYYY-MM-DD）'),
            'org_id' => array('type' => 'string', 'description' => '発注機関（nyusatsu_orgs の id）'), 'limit' => array('type' => 'integer', 'description' => '件数（既定30・最大200）')))),
    array('name' => 'nyusatsu_orgs', 'description' => '発注機関の一覧（公告の多い順）。都道府県・名前で絞る。',
        'inputSchema' => kny_schema_(array('pref' => array('type' => 'string', 'description' => '都道府県（愛知県 か 23）'), 'keyword' => array('type' => 'string', 'description' => '発注機関の名前に含む文字'), 'limit' => array('type' => 'integer', 'description' => '件数（既定30・最大200）')))),
    array('name' => 'nyusatsu_info', 'description' => '収録している公告の件数・発注機関の数・公告日の範囲・取り込んだ日時・都道府県ごとの件数。',
        'inputSchema' => kny_schema_(array())),
);
$MAP = array('nyusatsu_search' => 'search', 'nyusatsu_orgs' => 'orgs', 'nyusatsu_info' => 'info');

function kny_reply($id, $result) { fwrite(STDOUT, json_encode(array('jsonrpc' => '2.0', 'id' => $id, 'result' => $result), JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }
function kny_reply_err($id, $code, $msg) { fwrite(STDOUT, json_encode(array('jsonrpc' => '2.0', 'id' => $id, 'error' => array('code' => $code, 'message' => $msg)), JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }

while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === '') { continue; }
    $m = json_decode($line, true);
    if (!is_array($m)) { kny_reply_err(null, -32700, 'Parse error'); continue; }
    $id = isset($m['id']) ? $m['id'] : null;
    $method = isset($m['method']) ? (string)$m['method'] : '';
    if ($id === null) { continue; }
    switch ($method) {
        case 'initialize':
            kny_reply($id, array('protocolVersion' => isset($m['params']['protocolVersion']) ? (string)$m['params']['protocolVersion'] : '2025-06-18', 'capabilities' => array('tools' => new stdClass()),
                'serverInfo' => array('name' => 'knyusatsu', 'version' => '1.0.0'),
                'instructions' => 'Kurage 入札情報ナビ（官公需情報ポータルサイトの入札公告を発注機関ごと・都道府県ごとに一覧にする）を読むだけの窓口です。自社が受けられそうな入札公告を洗い出す、発注機関ごとの傾向を見る、営業会議の資料の下書きを作る、といった使い方をします。締切・開札日・入札結果は持っていないので、応募の前に元の公告（url）で確かめるよう添えてください。データを書き換えることはできません。'));
            break;
        case 'ping': kny_reply($id, array()); break;
        case 'tools/list': kny_reply($id, array('tools' => $TOOLS)); break;
        case 'tools/call':
            $name = isset($m['params']['name']) ? (string)$m['params']['name'] : '';
            $args = isset($m['params']['arguments']) ? (array)$m['params']['arguments'] : array();
            if (!isset($MAP[$name])) { kny_reply($id, array('content' => array(array('type' => 'text', 'text' => 'この道具は使えません: ' . $name)), 'isError' => true)); break; }
            list($ok, $text) = kny_bridge_api($MAP[$name], $args);
            kny_reply($id, array('content' => array(array('type' => 'text', 'text' => $text)), 'isError' => !$ok));
            break;
        default: kny_reply_err($id, -32601, 'Method not found: ' . $method);
    }
}
