<?php
/**
 * scripts/test_v342_retry_cap_and_throttle.php
 *
 * v3.42 回归：两处生产事故修复。
 *   A. 重试上限：一条消息文字发送持续失败不再无限拖住整批游标——
 *      第 1、2 次失败留企微重试（现状），第 3 次失败标记已处理、放弃该条，游标恢复前进。
 *      （事故：27 小时、每轮 95 条整批重放、同一客人消息在 chat_logs 重 119 行）
 *   B. 发送节流：每两次对企微发送 API 请求之间至少隔 200ms，防一轮连发 burst 撞限额。
 *
 * 单测教训（2026-12-02 v3.41 生产事故）：eval 抠函数测不到加载顺序 →
 * 必须配「入口可见性探针」：把 wecom_kf.php 复制成 api/ 下临时副本，在 token include
 * 之后、入口调用之前插一行 function_exists 断言，真跑一遍文件（见第 5 节）。
 *
 * 跑法：/Applications/MAMP/bin/php/php8.3.30/bin/php scripts/test_v342_retry_cap_and_throttle.php
 */
declare(strict_types=1);

$ROOT = dirname(__DIR__);
$src = (string)file_get_contents($ROOT . '/api/wecom_kf.php');

$pass = 0; $fail = 0;
function check(string $name, bool $cond): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS  $name\n"; }
    else { $fail++; echo "FAIL  $name\n"; }
}

// ── 0. 临时目录（被测函数支持注入计数/节流文件路径，全部落 tmp，不碰 logs/）──
$tmp = sys_get_temp_dir() . '/v342_test_' . uniqid('t', true);
@mkdir($tmp, 0777, true);

// ── 1. 取被测函数：wecom_kf.php 是过程式入口脚本，require 会真跑一遍 webhook，
//       所以只把文件末尾的两个 v3.42 函数抠出来 eval（函数体是真代码，不是重写）。──
$mark = "\nfunction wecomMsgSendFailure(";
$pos = strpos($src, $mark);
check('wecom_kf.php 里存在 wecomMsgSendFailure 定义', $pos !== false);
if ($pos === false) { echo "\nFATAL: 取不到被测函数，测试无法继续\n"; exit(1); }
eval(substr($src, $pos + 1));
check('wecomMsgSendFailure 已被加载为真函数', function_exists('wecomMsgSendFailure'));
check('wecomSendThrottle 已被加载为真函数', function_exists('wecomSendThrottle'));
check('两函数都没被包进 if (!function_exists)（条件声明不会编译期预注册）',
    strpos($src, "if (!function_exists('wecomMsgSendFailure')") === false
    && strpos($src, "if (!function_exists('wecomSendThrottle')") === false);

// ── 2. 重试上限语义（A）──
$cf = $tmp . '/counts_a.json';
$id = 'wm_v342_cap_test';
check('同一 msgid 第 1 次失败返回 false（维持现状留企微重试）', wecomMsgSendFailure($id, $cf) === false);
check('同一 msgid 第 2 次失败仍 false', wecomMsgSendFailure($id, $cf) === false);
check('同一 msgid 第 3 次失败返回 true（放弃该条）', wecomMsgSendFailure($id, $cf) === true);
check('同一 msgid 第 4 次仍 true', wecomMsgSendFailure($id, $cf) === true);
check('不同 msgid 独立计数（新 msgid 第 1 次 false）',
    wecomMsgSendFailure('wm_v342_other_msg', $cf) === false);

$cfEmpty = $tmp . '/counts_empty.json';
check('空 msgId 返回 false（按失败处理）', wecomMsgSendFailure('', $cfEmpty) === false);
check('空 msgId 不计数（连调 5 次也不会放弃，且不写计数文件）',
    wecomMsgSendFailure('', $cfEmpty) === false
    && wecomMsgSendFailure('', $cfEmpty) === false
    && wecomMsgSendFailure('', $cfEmpty) === false
    && wecomMsgSendFailure('', $cfEmpty) === false
    && !file_exists($cfEmpty));

$cfBad = $tmp . '/counts_bad.json';
file_put_contents($cfBad, '{{{这不是JSON');
$threw = false; $r = null;
try { $r = wecomMsgSendFailure('wm_v342_bad_json', $cfBad); } catch (\Throwable $e) { $threw = true; }
check('计数文件坏 JSON：不抛异常、按失败处理返回 false（不直接放弃）', !$threw && $r === false);
file_put_contents($cfBad, json_encode(['wm_v342_shape' => '标量值不是计数结构']));
$threw = false; $r = null;
try { $r = wecomMsgSendFailure('wm_v342_shape', $cfBad); } catch (\Throwable $e) { $threw = true; }
check('计数文件形状异常（值为标量）：容错不崩、从 1 重新计数返回 false', !$threw && $r === false);

$cfTtl = $tmp . '/counts_ttl.json';
file_put_contents($cfTtl, json_encode(['wm_v342_old' => ['count' => 2, 'ts' => time() - 86401]]));
check('超过 24h 的旧计数被清掉 → 重新从 1 计，返回 false（不会一进来就放弃）',
    wecomMsgSendFailure('wm_v342_old', $cfTtl) === false);

// ── 3. 节流语义（B）──
$tf = $tmp . '/last_send.txt';
wecomSendThrottle($tf);                    // 首次无记录 → 不等待，只落时间戳
$t0 = microtime(true);
wecomSendThrottle($tf);                    // 紧接着第二次 → 必须补足到 200ms
$d1 = (microtime(true) - $t0) * 1000;
check('连续两次调用，第二次等待 >= 150ms（200ms 间隔，宽松判据）', $d1 >= 150);
usleep(300000);
$t0 = microtime(true);
wecomSendThrottle($tf);                    // 距上次 >300ms → 不等待
$d2 = (microtime(true) - $t0) * 1000;
check('间隔 300ms 后不再等待（< 150ms）', $d2 < 150);
file_put_contents($tf, 'garbage_not_ms');
$threw = false; $d3 = 0.0;
try {
    $t0 = microtime(true);
    wecomSendThrottle($tf);
    $d3 = (microtime(true) - $t0) * 1000;
} catch (\Throwable $e) { $threw = true; }
check('上次发送记录损坏：静默容错、不等待、不抛异常', !$threw && $d3 < 150);

// ── 4. 源码锁：接线点穷举（删掉任何一处接线 → 本测试变红）──
check('两处重试上限分支已接线（roomcard reason reply failed / send_kf_message failed）',
    substr_count($src, 'wecomMsgSendFailure($msgId)') >= 2
    && substr_count($src, "msg abandoned after 3 send failures hash=") >= 2);
check('放弃分支先 markMsgProcessed 再放游标（原 2 处 + v3.42 新增 2 处 ≥ 4）',
    substr_count($src, "if (\$msgId !== '') markMsgProcessed(\$msgId);") >= 4);
check('节流调用点 >= 6（text / link / 小程序卡Ex / 小程序卡 / 媒体image+video / on_event欢迎语）',
    substr_count($src, 'wecomSendThrottle();') >= 6);
check('游标推进与不推进两条路径仍在（没动游标语义本体）',
    strpos($src, "if (\$batchHandled && \$nextCursor !== '')") !== false
    && strpos($src, 'cursor not advanced because batch handling failed') !== false);
check('ChatPipeline 两处失败分支维持原语义（非发送失败，不计数不动）',
    strpos($src, "wecom_kf_log('ChatPipeline failed: ' . get_class(\$e));") !== false
    && strpos($src, "wecom_kf_log('ChatPipeline returned failure');") !== false);
check('媒体失败仍不置 batchHandled（§5.3 口径没被动过）',
    strpos($src, '不阻断文字、不置 batchHandled') !== false);
check('enter_session 失败分支文案未动（42003 等 errcode 照旧只记日志）',
    strpos($src, "send_msg_on_event errcode=") !== false);

// ── 5. 入口可见性探针（2026-12-02 事故回归手法：eval 测不到加载顺序，必须真跑文件）──
$lines = explode("\n", $src);
$lastReq = 0;
foreach (array_slice($lines, 0, 110) as $i => $l) {
    $t = trim($l);
    if (str_starts_with($t, 'require_once') || str_starts_with($t, '$mediaInc') || strpos($t, 'is_file(') !== false) {
        $lastReq = $i;
    }
}
$probeCode = "if (getenv('PROBE_MODE')) { fwrite(STDOUT, 'DECLARED=' . (function_exists('wecomMsgSendFailure') && function_exists('wecomSendThrottle') ? 'YES' : 'NO') . PHP_EOL); exit(0); }";
$copyLines = array_merge(array_slice($lines, 0, $lastReq + 1), [$probeCode], array_slice($lines, $lastReq + 1));
$tmpCopy = $ROOT . '/api/_probe_tmp_wecom_v342.php';
check('探针副本可写入 api/（临时文件）', (bool)@file_put_contents($tmpCopy, implode("\n", $copyLines)));
putenv('PROBE_MODE=1');
$probeOut = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmpCopy) . ' 2>/dev/null');
@unlink($tmpCopy);
check('入口执行时 wecomMsgSendFailure 与 wecomSendThrottle 已可见（编译期预注册，防 undefined function）',
    strpos($probeOut, 'DECLARED=YES') !== false);
check('探针副本已删除（不在仓库里留垃圾）', !file_exists($tmpCopy));

// ── 清理临时目录 ──
foreach (glob($tmp . '/*') ?: [] as $f) @unlink($f);
@rmdir($tmp);

echo "\n结果: PASSED: {$pass}   FAILED: {$fail}\n";
exit($fail > 0 ? 1 : 0);
