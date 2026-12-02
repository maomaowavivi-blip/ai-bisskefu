<?php
/**
 * scripts/test_v341_wecom_chatlog_parity.php
 *
 * v3.41 回归：企微后台聊天记录必须 = 客人手机上实际收到的文字（一字不差）。
 *
 * 需求原话（苏鸣 2026-12-02）：
 *   「我要真实的看到和客人的全量聊天记录，你不可以加工的！图片和视频可以不给我重复，
 *     用已发入住指引图片，指引视频文字代替。其他的文字内容都要给我看全。」
 *   「我想看到和客户看到一模一样的文字内容」
 *
 * 三条被保护的性质：
 *   ① 原文保真：logWecomSentText 存的就是发出去的那个字符串（不 trim、不截断、不改标点）
 *   ② 一行不少：每一条实际发出的文字都有自己的行（含此前完全没存的间数引导/发卡原因/失败提示）
 *   ③ 一行不多：企微渠道 ChatPipeline / OrderGuidePick 不再写「客人没单独收到」的 assistant 行
 *
 * 全部用真库真函数：helper 走内存 SQLite，ChatPipeline::writeChatLog 用反射直接调，
 * 没有 mock 返回值，没有假数据。
 *
 * 跑法：/Applications/MAMP/bin/php/php8.3.30/bin/php scripts/test_v341_wecom_chatlog_parity.php
 */
declare(strict_types=1);

$ROOT = dirname(__DIR__);
require_once $ROOT . '/api/config.php';
require_once $ROOT . '/api/Intent.php';
require_once $ROOT . '/api/Workflow/AbstractWorkflow.php';
require_once $ROOT . '/api/ChatPipeline.php';

$pass = 0; $fail = 0;
function check(string $name, bool $cond): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS  $name\n"; }
    else { $fail++; echo "FAIL  $name\n"; }
}

// ── 0. 造库：内存 SQLite，列名与生产 chat_logs 一致（只建被测列）──
function makeDb(): PDO
{
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec("CREATE TABLE chat_logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        session_id TEXT, channel TEXT, intent TEXT, confidence REAL, slots TEXT,
        workflow TEXT, rendered_type TEXT, role TEXT, content TEXT,
        has_verified INTEGER, visitor_hash TEXT, source_ip TEXT, tokens INTEGER,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP
    )");
    return $db;
}

// ── 1. 取被测函数：wecom_kf.php 是过程式入口脚本，require 会真跑一遍 webhook，
//       所以只把文件尾部的 logWecomSentText 定义抠出来 eval（函数体是真代码，不是重写）。
//       注意 v3.41 之后它不再包在 if (!function_exists) 里（见第 10 节事故回归锁），
//       抠取标记改成函数声明本身。──
$src = (string)file_get_contents($ROOT . '/api/wecom_kf.php');
$mark = "\nfunction logWecomSentText(";
$pos = strpos($src, $mark);
check('wecom_kf.php 里存在 logWecomSentText 定义', $pos !== false);
if ($pos === false) { echo "\nFATAL: 取不到被测函数，测试无法继续\n"; exit(1); }
eval(substr($src, $pos + 1));
check('logWecomSentText 已被加载为真函数', function_exists('logWecomSentText'));

// ── 2. 原文保真（①）──
$db = makeDb();

$oneLine = '很高兴为您服务，下方是视频指引教程，为了您顺利入住，辛苦您花2分钟的时间浏览一下以下视频教程';
logWecomSentText($db, 's_parity', $oneLine, 'wxid_from', '127.0.0.1', 'OrderGuideDelivery', 'text');
$got = $db->query("SELECT content FROM chat_logs ORDER BY id DESC LIMIT 1")->fetchColumn();
check('单行文字逐字节相同（不加工）', $got === $oneLine);

// 客人实收的 M1 = 引导文字 + 订单信息 **合并成一条**（wecom_kf_order_guide.php:106-107），必须整条原样存
$m1 = $oneLine . "\n\n订单查询成功：\n房型：橙途·南风念丨蓝鲸世界\n入住：2026-12-02\n离店：2026-12-04";
logWecomSentText($db, 's_parity', $m1, 'wxid_from', '127.0.0.1', 'OrderGuideDelivery', 'text');
$got = $db->query("SELECT content FROM chat_logs ORDER BY id DESC LIMIT 1")->fetchColumn();
check('多行合并消息逐字节相同（换行与行序保留）', $got === $m1);
check('合并消息里的换行没有被吃掉', substr_count((string)$got, "\n") === 5);

$ws = "  前面有空格　后面有空格  ";
logWecomSentText($db, 's_parity', $ws, 'wxid_from', '127.0.0.1', 'wecom_kf', 'text');
$got = $db->query("SELECT content FROM chat_logs ORDER BY id DESC LIMIT 1")->fetchColumn();
check('首尾空格保留（helper 不 trim）', $got === $ws);

$long = str_repeat('入', 601);   // 客人实收可能是被通道层截到 600 的版本；库里就该存那个版本，不再二次加工
logWecomSentText($db, 's_parity', $long, 'wxid_from', '127.0.0.1', 'wecom_kf', 'text');
$got = (string)$db->query("SELECT content FROM chat_logs ORDER BY id DESC LIMIT 1")->fetchColumn();
check('601 字原文完整入库（helper 不再自行截断/加工）', mb_strlen($got) === 601 && $got === $long);

$emoji = '房间 WiFi 密码在房卡上哦～ 📶 有问题找管家：橙子：15676161693';
logWecomSentText($db, 's_parity', $emoji, 'wxid_from', '127.0.0.1', 'wecom_kf', 'text');
$got = $db->query("SELECT content FROM chat_logs ORDER BY id DESC LIMIT 1")->fetchColumn();
check('emoji / 全角标点 / 半角冒号混排不被改写', $got === $emoji);

// ── 3. 元数据与角色（②的归类口径不变）──
$row = $db->query("SELECT role, channel, workflow, rendered_type FROM chat_logs WHERE content LIKE '很高兴为您服务%' ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
check('role 恒为 assistant（房管端才能当"客服说的话"显示）', ($row['role'] ?? '') === 'assistant');
check('channel 固定写 wechat_kf', ($row['channel'] ?? '') === 'wechat_kf');
check('workflow 按调用方传参写入（OrderGuideDelivery）', ($row['workflow'] ?? '') === 'OrderGuideDelivery');

logWecomSentText($db, 's_meta', '您一共订了 2 间房,以下是各房间的云房卡～', 'wxid_from', '127.0.0.1', 'RoomCardDelivery', 'text');
$row = $db->query("SELECT workflow, rendered_type FROM chat_logs ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
check('发卡路径文字标 RoomCardDelivery（与既有发卡事件行口径一致）', ($row['workflow'] ?? '') === 'RoomCardDelivery');

logWecomSentText($db, 's_meta', '入住指引文字内容', 'wxid_from', '127.0.0.1', 'OrderGuideDelivery', 'guide');
$row = $db->query("SELECT rendered_type FROM chat_logs ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
check('指引文字标 rendered_type=guide（可与普通文字区分统计）', ($row['rendered_type'] ?? '') === 'guide');

// ── 4. 不该存的就不存 ──
$n0 = (int)$db->query('SELECT COUNT(*) FROM chat_logs')->fetchColumn();
logWecomSentText($db, 's_empty', '', 'wxid_from', '127.0.0.1', 'wecom_kf', 'text');
logWecomSentText($db, 's_empty', "  \n ", 'wxid_from', '127.0.0.1', 'wecom_kf', 'text');
$n1 = (int)$db->query('SELECT COUNT(*) FROM chat_logs')->fetchColumn();
check('空内容 / 纯空白不写行（企微本来也不发）', $n0 === $n1);

// ── 5. §3.7 红线：屏蔽逻辑仍在（对客文字本不该带密码，这里是兜底）──
logWecomSentText($db, 's_mask', 'lock_password: 889911，进屋后用', 'wxid_from', '127.0.0.1', 'wecom_kf', 'text');
$got = (string)$db->query("SELECT content FROM chat_logs ORDER BY id DESC LIMIT 1")->fetchColumn();
check('门锁密码值不入库（§3.7）', strpos($got, '889911') === false);
check('屏蔽只替值，句子结构仍在（可读性不塌）', strpos($got, '进屋后用') !== false);

logWecomSentText($db, 's_mask', 'lock_password：889911', 'wxid_from', '127.0.0.1', 'wecom_kf', 'text');
$got = (string)$db->query("SELECT content FROM chat_logs ORDER BY id DESC LIMIT 1")->fetchColumn();
check('全角冒号写法也被屏蔽', strpos($got, '889911') === false);

logWecomSentText($db, 's_mask', '请问房间密码是多少？', 'wxid_from', '127.0.0.1', 'wecom_kf', 'text');
$got = (string)$db->query("SELECT content FROM chat_logs ORDER BY id DESC LIMIT 1")->fetchColumn();
check('客人问「密码是多少」不被误屏蔽（不是键值对就不动）', $got === '请问房间密码是多少？');

// ── 6. 客人收到两次就存两行（不得静默去重）──
$db2 = makeDb();
for ($i = 0; $i < 2; $i++) {
    logWecomSentText($db2, 's_dup', '暂时没有查找到您的云房卡，请稍后重试或联系管家。', 'wxid_from', '127.0.0.1', 'RoomCardDelivery', 'text');
}
check('同内容发两次 → 存两行（真实反映客人收到两次）',
    (int)$db2->query('SELECT COUNT(*) FROM chat_logs')->fetchColumn() === 2);

// ── 7. fail-open：库写不进去绝不能影响发送（消息已经发出去了）──
$broken = new PDO('sqlite::memory:');
$broken->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);  // 无 chat_logs 表 → 必然抛错
$threw = false;
try {
    logWecomSentText($broken, 's_broken', '已经发给客人的话', 'wxid_from', '127.0.0.1', 'wecom_kf', 'text');
} catch (\Throwable $e) {
    $threw = true;
}
check('写库失败不抛异常（日志绝不阻断企微发送）', $threw === false);

// ── 8. 写入源收敛（③）：反射真调 ChatPipeline::writeChatLog ──
function pipeWrite(PDO $db, string $channel): void
{
    $intent = new IntentContext(Intent::ORDER_QUERY, 0.9, ['order_no' => '123456789']);
    $result = WorkflowResult::text('订单查询成功：房型：测试房', 'OrderQueryWorkflow');
    $m = new ReflectionMethod('ChatPipeline', 'writeChatLog');
    $m->setAccessible(true);
    $m->invoke(null, $db, 's_pipe_' . $channel, '我的订单号123456789', $intent, $result, $channel, 'vh', '127.0.0.1');
}

$db3 = makeDb();
pipeWrite($db3, 'web');
$rows = $db3->query("SELECT role, content FROM chat_logs ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
check('web 渠道行为不变：user + assistant 两行', count($rows) === 2 && ($rows[0]['role'] ?? '') === 'user' && ($rows[1]['role'] ?? '') === 'assistant');
check('web 渠道 assistant 仍是 Pipeline 原文（未受影响）', ($rows[1]['content'] ?? '') === '订单查询成功：房型：测试房');

pipeWrite($db3, 'openapi');
$rows = $db3->query("SELECT role FROM chat_logs WHERE session_id='s_pipe_openapi' ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
check('openapi 渠道也照旧写 assistant（改动只针对企微）', count($rows) === 2 && in_array('assistant', $rows, true));

pipeWrite($db3, 'wechat_kf');
$rows = $db3->query("SELECT role, content FROM chat_logs WHERE session_id='s_pipe_wechat_kf' ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
check('企微渠道不再写 assistant 行（那句客人没单独收到，一行不多）', count($rows) === 1 && ($rows[0]['role'] ?? '') === 'user');
check('企微渠道客人原话仍原文入库（一行不少）', ($rows[0]['content'] ?? '') === '我的订单号123456789');

// ── 9. 源码锁：每个文字发送出口都必须挂着原文入库（删掉任何一处 → 测试变红）──
$sendCalls = preg_match_all('/logWecomSentText\s*\(/', $src);
check('wecom_kf.php 原文入库调用点 ≥ 6 处（指引文字/订单信息/间数引导/发卡失败提示/普通回复/欢迎语）', $sendCalls >= 6);
check('指引文字发送点接了原文入库', strpos($src, "'OrderGuideDelivery', ((") !== false);
check('间数引导那句已补原文入库（此前完全没存）', strpos($src, '$roomCountTip') !== false);
check('发卡全败提示已补原文入库', strpos($src, 'logWecomSentText($db, $sessionId, (string)$failTip') !== false);
check('普通回复按 workflow 真值入库（房管端归类口径不变）', strpos($src, "\$result['data']['workflow'] ?? 'wecom_kf'") !== false);
check('欢迎语已入库（此前只发不存，房管端看不到这一句）',
    strpos($src, "'Welcome',") !== false
    && strpos($src, "'wecom_kf_' . substr(sha1(\$externalUserId), 0, 16)") !== false);
check('欢迎语落在同一会话（会话 id 算法与 processKfEvent 一致，不产生孤立会话）',
    substr_count($src, "'wecom_kf_' . substr(sha1(") >= 2);

check('普通回复用**发卡前取出的** workflow 变量（不用被发卡循环覆盖的 $result）',
    strpos($src, '$replyWorkflow, $replyRenderType') !== false
    && strpos($src, '$replyWorkflow   = (string)($result') !== false);
check('任何原文入库调用都不读 $result[...]（qa P2#1 修复锁：$result 在发卡循环被原地覆盖）',
    preg_match('/logWecomSentText\([^;]*\$result\[/s', $src) === 0);
check('选房轮图片占位与指引图片占位文案已统一（房管端读起来一致）',
    strpos($src, "'已发入住指引图片 ' . \$pickImgSent . ' 张'") !== false
    && strpos($src, "'已发送入住指引（选房轮）：'") === false);

$cp = (string)file_get_contents($ROOT . '/api/ChatPipeline.php');
check('ChatPipeline 企微跳过 assistant 行的守卫仍在', strpos($cp, "if (\$channel !== 'wechat_kf') {") !== false);
$ogp = (string)file_get_contents($ROOT . '/api/OrderGuidePick.php');
check('OrderGuidePick 企微跳过 assistant 行的守卫仍在（选房轮不双存）', strpos($ogp, "if (\$channel !== 'wechat_kf') {") !== false);

// 图片占位改成只写图片，避免与原文行重复（苏鸣：图片用一行文字代替即可）
check('入住指引图片占位改为「已发入住指引图片 N 张」', strpos($src, "'已发入住指引图片 '") !== false);
check('旧的「已发送入住指引：文字 + N 图」双记号已消失（防重复行）', strpos($src, "'已发送入住指引：' . implode") === false);

// ── 10. 入口声明可见性（2026-12-02 生产事故回归锁）──
// 事故根因：logWecomSentText 当时包在 `if (!function_exists(...))` 里 → PHP 不做编译期预注册，
// 而本文件第 97 行就执行 handleCallback() 跑完整条回复链路 → 调用时函数还不存在
// → Call to undefined function 致命错误 → 文字已发出但请求中断（卡片/视频不发、
// 消息未标记已处理 → 企微重推 → 客人收到 3 条重复 → 撞 95001 条数上限、收不到房卡）。
// 这个探针**真跑一遍文件**（不是读源码猜），断言入口执行时函数已可见。
$lines = explode("\n", $src);
$lastReq = 0;
foreach (array_slice($lines, 0, 110) as $i => $l) {
    $t = trim($l);
    if (str_starts_with($t, 'require_once') || str_starts_with($t, '$mediaInc') || strpos($t, 'is_file(') !== false) {
        $lastReq = $i;
    }
}
$entryLine = 0;
foreach ($lines as $i => $l) { if (trim($l) === 'handleCallback();') { $entryLine = $i + 1; break; } }
$declLine = 0;
foreach ($lines as $i => $l) { if (strpos($l, 'function logWecomSentText') === 0) { $declLine = $i + 1; break; } }

$probeCode = "if (getenv('PROBE_MODE')) { fwrite(STDOUT, 'DECLARED=' . (function_exists('logWecomSentText') ? 'YES' : 'NO') . PHP_EOL); exit(0); }";
$copyLines = array_merge(array_slice($lines, 0, $lastReq + 1), [$probeCode], array_slice($lines, $lastReq + 1));
$tmpCopy = $ROOT . '/api/_probe_tmp_wecom_entry.php';
check('探针副本可写入 api/（临时文件）', (bool)@file_put_contents($tmpCopy, implode("\n", $copyLines)));
putenv('PROBE_MODE=1');
$probeOut = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmpCopy) . ' 2>/dev/null');
@unlink($tmpCopy);
check('入口执行时 logWecomSentText 已声明（防 undefined function 致命错误）',
    strpos($probeOut, 'DECLARED=YES') !== false);
check('函数未被包在 if (!function_exists) 里（条件声明不会编译期预注册）',
    strpos($src, "if (!function_exists('logWecomSentText')") === false);
check('函数声明在文件内（结构：入口 ' . $entryLine . ' 行 / 声明 ' . $declLine . ' 行，靠预注册而非顺序）',
    $entryLine > 0 && $declLine > 0);

echo "\n结果: PASSED: {$pass}   FAILED: {$fail}\n";
exit($fail > 0 ? 1 : 0);
