<?php
/**
 * scripts/test_v340_order_fail_reply.php
 *
 * v3.40 — 查单失败话术分流单测
 *
 * 覆盖：
 *   1. 11 位手机号 → 手机号专用话术（不去中台查）
 *   2. 中台说未到入住日 → 入住相关话术
 *   3. 中台说查无此单 → 核对订单号话术
 *   4. 中台无消息 → 保守兜底
 *   5. 三条硬红线：无「请稍后重试」/ 无「云房卡」 / 不承诺「入住当天一定能查」
 *   6. looksLikeMobileNumber 边界
 *
 * 全部通过 → exit 0；有失败 → exit 1 并打印失败项
 */

declare(strict_types=1);

$D = dirname(__DIR__);
require_once $D . '/api/helpers/order_candidate.php';
require_once $D . '/api/CenterApi.php';
require_once $D . '/api/Workflow/OrderQueryWorkflow.php';

$FAILED = [];
$PASSED = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $FAILED, $PASSED;
    if ($ok) {
        $PASSED++;
        return;
    }
    $FAILED[] = $name . ($detail !== '' ? ' → ' . $detail : '');
}

$HANDOFF = "请拨打电话联系管家：\n橙子：15676161693\n小雨：17677192204\n小莉：18577842171";

// ────────────────────────────────────────────
// 1. 11 位手机号 → 专用话术
// ────────────────────────────────────────────
$r = orderNotFoundReply('13466252977', CenterApi::BIZ_MSG_ORDER_NOT_FOUND, '', $HANDOFF);
check('手机号话术：识别为手机号', str_contains($r, '手机号'), $r);
check('手机号话术：不提订单查不到', !str_contains($r, '没有查到这笔订单'), $r);
check('手机号话术：引导去订单详情页', str_contains($r, '订单详情页'), $r);

// ────────────────────────────────────────────
// 2. 中台说未到入住日
// ────────────────────────────────────────────
$r = orderNotFoundReply('5044067765915676634', '入住当天才能自助生成云房卡哦，请当天再来生成入住云房卡。', '', $HANDOFF);
check('未到入住日：说明订单已收到', str_contains($r, '您的订单已收到'), $r);
check('未到入住日：说明入住当天开放查询', str_contains($r, '入住当天'), $r);
check('未到入住日：带管家电话', str_contains($r, '橙子'), $r);
check('未到入住日：不承诺一定能查到', !str_contains($r, '一定能查'), $r);

// ────────────────────────────────────────────
// 2b. 订单已过期
// ────────────────────────────────────────────
$r = orderNotFoundReply('5044067765915676634', '该订单已过期，无法生成房卡', '', $HANDOFF);
check('已过期：说明已过期', str_contains($r, '已过期'), $r);
check('已过期：不出现房卡字样', !str_contains($r, '云房卡'), $r);

// ────────────────────────────────────────────
// 3. 中台说查无此单
// ────────────────────────────────────────────
$r = orderNotFoundReply('5044067765963775311', '未找到该渠道订单号，请核对后重试', '', $HANDOFF);
check('查无此单：提示核对订单号', str_contains($r, '订单详情页核对'), $r);
check('查无此单：带管家电话', str_contains($r, '橙子'), $r);

// ────────────────────────────────────────────
// 4. 中台无消息（内部标记）
// ────────────────────────────────────────────
$r = orderNotFoundReply('5044067765963775311', CenterApi::BIZ_MSG_ORDER_NOT_FOUND, '', $HANDOFF);
check('查无此单(标记)：提示核对订单号', str_contains($r, '订单详情页核对'), $r);

// ────────────────────────────────────────────
// 5. 中台完全无消息 → 保守兜底
// ────────────────────────────────────────────
$r = orderNotFoundReply('5044067765963775311', null, '', $HANDOFF);
check('无消息：兜底话术', str_contains($r, '没有查到这笔订单'), $r);
check('无消息：带管家电话', str_contains($r, '橙子'), $r);

// ────────────────────────────────────────────
// 6. 重复发送提示追加在末尾
// ────────────────────────────────────────────
$r = orderNotFoundReply('5044067765963775311', null, '您刚已发送过这个订单号，我们正在核实中，请勿重复发送。', $HANDOFF);
check('重复提示：已追加', str_contains($r, '请勿重复发送'), $r);

// ────────────────────────────────────────────
// 7. 三条硬红线（对所有分支跑一遍）
// ────────────────────────────────────────────
$cases = [
    ['13466252977', CenterApi::BIZ_MSG_ORDER_NOT_FOUND],
    ['5044067765915676634', '入住当天才能自助生成云房卡哦'],
    ['5044067765963775311', '未找到该渠道订单号，请核对后重试'],
    ['5044067765963775311', null],
    ['5044067765963775311', '某个无法识别的中台消息'],
];
foreach ($cases as $i => [$no, $biz]) {
    $r = orderNotFoundReply($no, $biz, '', $HANDOFF);
    check("红线[$i]：不得出现「请稍后重试」", !str_contains($r, '请稍后重试'), $r);
    check("红线[$i]：不得出现「云房卡」", !str_contains($r, '云房卡'), $r);
    check("红线[$i]：不得承诺「当天一定能查」", !str_contains($r, '一定能查'), $r);
    check("红线[$i]：不得出现旧兜底文案", !str_contains($r, '暂时没有查找到您的云房卡'), $r);
}

// ────────────────────────────────────────────
// 8. looksLikeMobileNumber 边界
// ────────────────────────────────────────────
$mobile = ['13466252977', '18877173715', '18178460949', '15717779079', '18278590957', '19807148108'];
foreach ($mobile as $m) {
    check("手机号识别：$m", looksLikeMobileNumber($m) === true);
}
$notMobile = [
    '5044067765915676634',  // 19 位真实订单号
    '5044067766512766154',  // 19 位
    '1128152459387692',    // 16 位
    '101461995820',        // 12 位
    '101603043848',        // 12 位
    '123456789',           // 9 位测试单
    '01111111111',         // 11 位但首位 0
    '69802811411',         // 11 位但首位 6（生产失败号真实样本）→ 苏鸣判据「开头是1」，故不算手机号
    '1346625297',          // 10 位
    '134662529770',        // 12 位
    '',                    // 空
    'abcdefghijk',         // 非数字
];
foreach ($notMobile as $m) {
    check("非手机号：{$m}", looksLikeMobileNumber($m) === false);
}

// ────────────────────────────────────────────
// 9. 中台内部标记不应泄露给客人
// ────────────────────────────────────────────
$r = orderNotFoundReply('5044067765963775311', CenterApi::BIZ_MSG_ORDER_NOT_FOUND, '', $HANDOFF);
check('内部标记不泄露', !str_contains($r, CenterApi::BIZ_MSG_ORDER_NOT_FOUND), $r);

echo "PASSED: $PASSED\n";
if (!empty($FAILED)) {
    echo "FAILED: " . count($FAILED) . "\n";
    foreach ($FAILED as $f) echo "  ✗ $f\n";
    exit(1);
}
echo "test_v340_order_fail_reply: OK\n";
exit(0);
