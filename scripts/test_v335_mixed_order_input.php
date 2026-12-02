<?php
/**
 * scripts/test_v335_mixed_order_input.php
 *
 * v3.35.2 回归：中文/文字前后缀 + 订单号混合输入必须能查到订单。
 * 生产报障：`美团123456789` / `查单123456789` 意图判为 ORDER_QUERY 却查单失败。
 *
 * 跑法：/Applications/MAMP/bin/php/php8.3.30/bin/php scripts/test_v335_mixed_order_input.php
 */
declare(strict_types=1);
require_once __DIR__ . '/../api/config.php';
require_once __DIR__ . '/../api/helpers/order_candidate.php';
require_once __DIR__ . '/../api/sidecar/SidecarIntent.php';

$pass = 0; $fail = 0;
function check(string $name, bool $cond): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS  $name\n"; }
    else { $fail++; echo "FAIL  $name\n"; }
}

// ── 1. 提取函数本身（不依赖 DB / 中台）──
check('中文前缀「美团」+ 订单号 → 抠出数字',
    extractOrderCandidate('美团123456789') === '123456789');
check('中文前缀「查单」+ 订单号 → 抠出数字',
    extractOrderCandidate('查单123456789') === '123456789');
check('「查一下」+ 订单号 → 抠出数字',
    extractOrderCandidate('查一下123456789') === '123456789');
check('长订单号带中文前后缀 → 抠出数字',
    extractOrderCandidate('酒店订单号是：1128140821351313，谢谢') === '1128140821351313');
check('纯数字订单号不变',
    extractOrderCandidate('123456789') === '123456789');
check('order_query: 前缀由 workflow 单独处理，提取函数也能抠出',
    extractOrderCandidate('order_query:123456789') === '123456789');
check('短房号 10002 不当订单号',
    extractOrderCandidate('房间 10002') === '');
check('日期 2026-11-27 不当订单号（用 extractOrderCandidate 而非 extractOrderNo）',
    extractOrderCandidate('2026-11-27') === '');

// ── 2. 端到端：走 OrderQueryWorkflow，验证中文+订单号混合真能查到 ──
$db = getDB();
require_once __DIR__ . '/../api/Intent.php';
require_once __DIR__ . '/../api/AgentConfig.php';
require_once __DIR__ . '/../api/Workflow/AbstractWorkflow.php';
require_once __DIR__ . '/../api/Workflow/OrderQueryWorkflow.php';

// 安全垫前提：本地三段配置必须为空，否则 reply 会带引导文字
foreach (['precheckin','during','after'] as $k) {
    if (pcGet($db, 'order_reply.text.' . $k, '') !== '') {
        echo "SKIP 端到端用例：本地三段配置非空（安全垫前提不满足）\n";
        break;
    }
}

$runQuery = function (string $msg) use ($db): array {
    $ctx = new IntentContext();
    $ctx->intent = Intent::ORDER_QUERY;
    $ctx->slots['original_message'] = $msg;
    $ctx->slots['channel'] = 'web';
    $wf = new OrderQueryWorkflow($db, new AgentConfig($db), $ctx, [], 'mix_test_' . md5($msg), '', '127.0.0.1');
    $r = $wf->handle();
    return [$r->text, $r->extra];
};

foreach (['美团123456789', '查单123456789', '查一下123456789'] as $msg) {
    [$text, $extra] = $runQuery($msg);
    check("端到端「{$msg}」→ 查到订单（不是 ORDER_NOT_FOUND）",
        mb_strpos($text, '订单查询成功') !== false);
    check("端到端「{$msg}」→ 房型正确", mb_strpos($text, '测试房123456789') !== false);
}

// ── 2b. qa 方案审建议的边界守卫 ──
check('/u 反例：加 /u 后中文+数字抠不出（防止后人误加修饰符）',
    preg_match('/\b(\d{8,30})\b/u', '美团123456789') === 0);
check('多段数字取首个（与发卡链路同口径）',
    extractOrderCandidate('123456789 987654321') === '123456789');
check('字母+数字订单号保原文（extractOrderCandidate 比 SidecarIntent 版安全）',
    extractOrderCandidate('ABC12345678') === '');
// qa 方案审：裸前缀 `order_query:` 因正则 `(.+)` 要求至少一字符 → 走不到引导分支，
// 原文送中台 → NOT_FOUND。这是补丁前的既有行为，必须逐字节不变（防悄悄变化）。
check('order_query: 裸前缀 → NOT_FOUND 逐字节不变', (function () use ($db) {
    $ctx = new IntentContext();
    $ctx->intent = Intent::ORDER_QUERY;
    $ctx->slots['original_message'] = 'order_query:';
    $ctx->slots['channel'] = 'web';
    $wf = new OrderQueryWorkflow($db, new AgentConfig($db), $ctx, [], 'bare_prefix', '', '127.0.0.1');
    return $wf->handle()->text === ORDER_NOT_FOUND_REPLY;
})());

// ── 协议锁（v3.40 新增，防后人改坏去重协议 → 线上双发矛盾消息）──
// 企微渠道必须**逐字节**返回常量，否则 wecom_kf_roomcard_v37.php:146 相等判断失效
// → 我们的话术与中台 msg 两条同时发出（「您的订单已收到」vs「未找到该渠道订单号」互相矛盾）。
check('协议锁：wechat_kf 渠道查单失败必须逐字节等于 ORDER_NOT_FOUND_REPLY', (function () use ($db) {
    $ctx = new IntentContext();
    $ctx->intent = Intent::ORDER_QUERY;
    $ctx->slots['original_message'] = 'order_query:';
    $ctx->slots['channel'] = 'wechat_kf';
    $wf = new OrderQueryWorkflow($db, new AgentConfig($db), $ctx, [], 'wecom_lock', '', '127.0.0.1');
    return $wf->handle()->text === ORDER_NOT_FOUND_REPLY;
})());

// ── 2b. v3.40 手机号当订单号 → 追加提醒（话术原文由苏鸣 2026-12-02 指定）──
// 生产实测：51 个失败号里 9 个是 11 位 1 开头的手机号，客人拿手机号查单必然查不到。
$PHONE_HINT = '请确认您输入的是平台订单号，而不是手机号。';
$runCh = function (string $msg, string $ch, string $sid) use ($db) {
    $ctx = new IntentContext();
    $ctx->intent = Intent::ORDER_QUERY;
    $ctx->slots['original_message'] = $msg;
    $ctx->slots['channel'] = $ch;
    return (new OrderQueryWorkflow($db, new AgentConfig($db), $ctx, [], $sid, '', '127.0.0.1'))
        ->handle()->text;
};
// web/H5 端：原句之后追加一句，**仍是同一条消息**（苏鸣 2026-12-02 要求不多发）
check('web+手机号(18877173715) → 原句+手机号提醒，且仍为一条消息',
    $runCh('18877173715', 'web', 'hint_web') === ORDER_NOT_FOUND_REPLY . "\n" . $PHONE_HINT);
// 企微端不追加：那边 replyText 被 v37:146 抑制、客人实收中台 msg，
// 追加会导致「我们的话术 + 中台 msg」两条同时发出 → 违反「不可以多发一条消息」
check('企微+手机号 → 只返回原句（不多发、保住去重协议）',
    $runCh('18877173715', 'wechat_kf', 'hint_wx') === ORDER_NOT_FOUND_REPLY);
// 防误伤 A：11 位但非 1 开头（69802811411）不是手机号 → 不得加这句
check('web+11位非1开头(69802811411) → 不加手机号提醒',
    $runCh('69802811411', 'web', 'hint_non1') === ORDER_NOT_FOUND_REPLY);
// 防误伤 B：中台真实订单号存在 1 开头的 12 位/16 位形态，只按"开头是1"判会把真订单号说成手机号
check('web+1开头12位(101461995820) → 不加手机号提醒（防误伤真订单号）',
    $runCh('101461995820', 'web', 'hint_12d') === ORDER_NOT_FOUND_REPLY);
// 话术原文锁：苏鸣指定的这句一字不得改
check('话术原文锁：提醒句逐字等于苏鸣 2026-12-02 指定文案',
    $PHONE_HINT === '请确认您输入的是平台订单号，而不是手机号。');

// ── 3. 不误伤：order_query: 前缀仍最高优先 ──
[$text] = $runQuery('order_query:123456789');
check('order_query: 前缀仍正常', mb_strpos($text, '订单查询成功') !== false);

// ── 4. 不误伤：纯文字非订单号仍返回 ORDER_NOT_FOUND ──
[$text] = $runQuery('今天天气不错');
check('非订单号文字 → 维持 ORDER_NOT_FOUND 兜底',
    $text === ORDER_NOT_FOUND_REPLY);

// ── 5. 话术现状锁（v3.40 新增）──────────────────────────────
// 苏鸣 2026-12-02：「回复内容是很严谨的事情，以后要修改必须经过我同意」，
// 且「中台回复他在中台侧处理」→ AI 客服侧不得自行改这句对客话术。
// 这条断言把**当前线上原句**钉死：谁未批先改话术，ACCEPT.sh 立即变红，
// 必须显式改这条断言（= 留下"已获同意"的痕迹）才能通过。
// 已备好但**未启用**的新话术生成器见 OrderQueryWorkflow::orderNotFoundReply() + 53 项单测。
check('话术现状锁：兜底句未经苏鸣同意不得改动',
    ORDER_NOT_FOUND_REPLY === '暂时没有查找到您的云房卡，请稍后重试或联系管家。');

echo "\n== mixed order input: $pass passed, $fail failed ==\n";
exit($fail === 0 ? 0 : 1);
