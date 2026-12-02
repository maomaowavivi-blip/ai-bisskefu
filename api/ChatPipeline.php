<?php
/**
 * api/ChatPipeline.php
 *
 * v3.3 PR2 — 串联 Classifier → Router → Renderer
 *
 * 修正 5：拆出 chat.php 主循环
 * 修正 13：限流逻辑内联（不开新文件）
 * 修正 19：开关读 platform_config.pipeline.enabled
 * 修正 20-21：Pipeline 返回 [code, msg, data] 结构，不调 chatResponse
 * 修正 24：顶部 try/catch
 * 修正 25：不缓存开关（每次读 platform_config，~1ms）
 * 修正 31：放弃 static cache（PHP-FPM 多进程行为不一致）
 * 修正 32：Pipeline 入口只 new AgentConfig 一次
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/Intent.php';
require_once __DIR__ . '/IntentClassifier.php';
require_once __DIR__ . '/IntentRouter.php';
require_once __DIR__ . '/SessionState.php';
require_once __DIR__ . '/ReplyRenderer.php';
require_once __DIR__ . '/OrderGuidePick.php'; // v3.35：多房选房早退（蓝图 §7.5）
require_once __DIR__ . '/chat_helpers.php';

final class ChatPipeline
{
    /**
     * 主入口
     *
     * @param string $sessionId
     * @param string $message
     * @param array $history
     * @param \PDO $db
     * @param string $channel web / wechat_mp / wechat_msg / openapi / api
     * @param string $visitorHash
     * @param string $ip
     * @return array { code, msg, data }
     */
    public static function process(
        string $sessionId,
        string $message,
        array $history,
        \PDO $db,
        string $channel = 'web',
        string $visitorHash = '',
        string $ip = ''
    ): array {
        try {
            $sessionId = trim($sessionId);
            $message = trim($message);
            $visitorHash = trim($visitorHash);
            $channel = trim($channel);
            if ($sessionId === '' || strlen($sessionId) > 128 || !preg_match('/^[A-Za-z0-9_.:-]+$/D', $sessionId)) {
                return ['code' => 400, 'msg' => 'session_id格式不正确', 'data' => null];
            }
            if ($message === '' || mb_strlen($message) > 2000) {
                return ['code' => 400, 'msg' => '消息不能为空或过长', 'data' => null];
            }
            if ($visitorHash !== '' && (strlen($visitorHash) > 128 || !preg_match('/^[A-Za-z0-9_.:-]+$/D', $visitorHash))) {
                return ['code' => 400, 'msg' => 'visitor_hash格式不正确', 'data' => null];
            }
            if (!in_array($channel, ['web', 'wechat_kf', 'wechat_mp', 'wechat_msg', 'openapi', 'api'], true)) {
                return ['code' => 400, 'msg' => 'channel格式不正确', 'data' => null];
            }
            $clientIp = requestClientIp($ip);

            // 修正 32：Pipeline 入口只 new 一次
            $config = new \AgentConfig($db);

            // 修正 19 + 25：每次读 platform_config，不缓存
            // 注：AgentConfig::get() 只查 agent.* / plugin.* 字段，pipeline.enabled 不在其列
            // 这里直接 SQL 查 platform_config
            $pipelineEnabled = false;
            try {
                $stmt = $db->query("SELECT value FROM platform_config WHERE `key` = 'pipeline.enabled' LIMIT 1");
                $val = $stmt->fetchColumn();
                $pipelineEnabled = ($val === 'true');
            } catch (\Throwable $e) {
                error_log('[ChatPipeline] read pipeline.enabled failed: ' . get_class($e));
            }
            if (!$pipelineEnabled) {
                throw new \RuntimeException('Pipeline disabled');
            }

            // 修正 28：history 防御
            $history = is_array($history) ? $history : [];

            // 修正 13：限流内联（20 req/min/IP）
            $rateResult = self::enforceRateLimit($db, $clientIp);
            if ($rateResult !== null) {
                return $rateResult;
            }

            // 安全拦截（保留现有 chat.php checkInputSafety）
            $safetyReply = checkInputSafety($message, $config);
            if ($safetyReply !== null) {
                return [
                    'code' => 0,
                    'msg' => 'ok',
                    'data' => ReplyRenderer::renderText($safetyReply),
                ];
            }

            // 修正 30：Persona 加载
            $stmt = $db->query('SELECT * FROM persona_config ORDER BY id DESC LIMIT 1');
            $persona = $stmt->fetch() ?: [];

            // 加载会话状态（SessionState）
            $sessionState = SessionState::load($db, $sessionId);
            // 把 history 塞进 sessionState（给 PromptEngine 用）
            $sessionState['history'] = $history;

            // v3.35 — 多房选房早退（蓝图 §7.5.1）：必须在 IntentClassifier::classify() 之前，
            // 否则客人回的裸序号/房号会被分类成 UNKNOWN / ROOM_QUERY。
            // tryHandle 内部全 catch、fail-open：新表未建/无选房状态时返回 null，全渠道不受影响（qa C6）。
            // 返回结构与正常路径形状一致（intent/confidence/workflow/reasoning 齐全），
            // chat_logs 由 pick 侧补写 user+assistant 两行（P2-11）。
            $pick = OrderGuidePick::tryHandle($db, $sessionId, $message, $channel, $visitorHash, $clientIp);
            if ($pick !== null) {
                return $pick;
            }

            // Intent 分类
            $intentCtx = IntentClassifier::classify($message, [
                'db' => $db,
                'config' => $config,
                'history' => $history,
                'session' => $sessionState,
            ]);
            // 把本轮消息塞进 slots，供 Workflow 使用
            $intentCtx->slots['original_message'] = $message;
            // v3.30：AbstractWorkflow 基类无 channel 字段，沿用 slots 传参先例注入渠道
            //（OrderQueryWorkflow 写 session_order_links 绑定表用）
            $intentCtx->slots['channel'] = $channel;

            // 路由 → Workflow
            $result = IntentRouter::route(
                $db,
                $config,
                $intentCtx,
                $sessionState,
                $sessionId,
                $visitorHash,
                $clientIp
            );

            // 渲染
            $data = ReplyRenderer::render($result, $channel);
            // 决策 3：打点字段（前端 console 用）
            $data['intent'] = $intentCtx->intent;
            $data['confidence'] = $intentCtx->confidence;
            $data['workflow'] = $result->workflowName;
            $data['reasoning'] = $intentCtx->reasoning;

            // 写 chat_logs（intent / workflow 已填）
            self::writeChatLog($db, $sessionId, $message, $intentCtx, $result, $channel, $visitorHash, $clientIp);

            return [
                'code' => 0,
                'msg' => 'ok',
                'data' => $data,
            ];
        } catch (\PDOException $e) {
            error_log('[ChatPipeline] DB error: ' . get_class($e) . ' | session_hash=' . substr(sha1($sessionId), 0, 10));
            return ['code' => 500, 'msg' => '系统繁忙，请稍后再试', 'data' => null];
        } catch (\Throwable $e) {
            error_log('[ChatPipeline] Fatal: ' . get_class($e) . ' | session_hash=' . substr(sha1($sessionId), 0, 10));
            return ['code' => 500, 'msg' => '系统繁忙，请稍后再试', 'data' => null];
        }
    }

    /**
     * 修正 13：限流内联（不开新文件）
     * 复制 chat.php:287-303 逻辑
     * 返回 null 表示通过；返回 array 表示超限（429）
     */
    private static function enforceRateLimit(\PDO $db, string $ip): ?array
    {
        $ip = requestClientIp($ip);
        $rateKey = 'rl:' . $ip;
        $st = $db->prepare("SELECT `count`, window_start, window_start > DATE_SUB(NOW(), INTERVAL 1 MINUTE) AS in_window FROM rate_limits WHERE key_str = ?");
        $st->execute([$rateKey]);
        $rl = $st->fetch();
        if ($rl && intval($rl['in_window']) === 1) {
            $db->prepare("UPDATE rate_limits SET `count` = `count` + 1 WHERE key_str = ?")->execute([$rateKey]);
        } else {
            $db->prepare("INSERT INTO rate_limits (key_str, `count`, window_start) VALUES (?, 1, NOW()) ON DUPLICATE KEY UPDATE `count` = 1, window_start = NOW()")->execute([$rateKey]);
        }
        $stmt = $db->prepare("SELECT `count` FROM rate_limits WHERE key_str = ?");
        $stmt->execute([$rateKey]);
        $currentCount = intval($stmt->fetchColumn());
        if ($currentCount > 20) {
            // 修正 20：不能调 chatResponse，返统一结构
            return ['code' => 429, 'msg' => '请求过于频繁，请稍后再试', 'data' => null];
        }
        return null;
    }

    /**
     * 写 chat_logs（带 intent / workflow 字段）
     */
    private static function writeChatLog(
        \PDO $db,
        string $sessionId,
        string $message,
        IntentContext $intentCtx,
        WorkflowResult $result,
        string $channel,
        string $visitorHash,
        string $ip
    ): void {
        try {
            $stmt = $db->prepare(
                'INSERT INTO chat_logs (session_id, channel, intent, confidence, slots, workflow, rendered_type, role, content, has_verified, visitor_hash, source_ip, tokens)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            // user message
            $stmt->execute([
                $sessionId,
                $channel,
                $intentCtx->intent,
                $intentCtx->confidence,
                json_encode($intentCtx->slots, JSON_UNESCAPED_UNICODE),
                $result->workflowName,
                $result->renderType,
                'user',
                $message,
                0,
                $visitorHash,
                $ip,
                0,
            ]);
            // assistant reply
            // v3.41 企微渠道例外：**不在这里写 assistant 行**。
            // 原因（苏鸣 2026-12-02 要求「后台要和客人看到一模一样的文字，不可以加工」）：
            //   $result->text 是「系统准备说的话」，但企微通道层经常不原样发它 ——
            //   查单成功时它被 M1（分时段引导文字 + 订单信息）取代且**不再单独发送**
            //   （wecom_kf.php 「视为本次已回复」），客人其实没收到这一句；
            //   而真正发出的 M1/间数引导/发卡原因/失败提示此前一个字都没存。
            //   所以企微的 assistant 记录改由 wecom_kf.php:logWecomSentText 在
            //   **每条消息发送成功的那一刻**按原文写入：一行不少、一行不多、顺序=客人收到顺序。
            //   user 行照旧（客人说的话本来就原文入库）。其他渠道（web/H5/openapi）行为完全不变。
            if ($channel !== 'wechat_kf') {
                $stmt->execute([
                    $sessionId,
                    $channel,
                    $intentCtx->intent,
                    $intentCtx->confidence,
                    json_encode($intentCtx->slots, JSON_UNESCAPED_UNICODE),
                    $result->workflowName,
                    $result->renderType,
                    'assistant',
                    $result->text,
                    $result->isVerified ? 1 : 0,
                    $visitorHash,
                    $ip,
                    0,  // Pipeline 不算 tokens（统计成本改用 callAI usage）
                ]);
            }   // v3.41：企微渠道跳过 assistant 行的 if 收尾
        } catch (\Throwable $e) {
            error_log('[ChatPipeline] writeChatLog failed: ' . get_class($e));
        }
    }
}
