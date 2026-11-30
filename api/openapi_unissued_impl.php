<?php
// api/openapi_unissued_impl.php
// v3.37 — 未发卡客户列表（被 openapi_room_chats.php 在 mode=unissued 时 require）
// 作用域内已有：$db (PDO)、$body、$keyRecord（鉴权已通过，同一把房管 token）
// 本文件末尾 ok() 自动 exit，不返回主接口原逻辑。
// $db 由 require 方（openapi_room_chats.php）作用域提供；保险起见缺失时自建。
if (!isset($db) || !($db instanceof PDO)) {
    $db = getDB();
}

// ── 1. 时间窗口：[昨天00:00, 现在) —— 与原接口 v3.30 默认口径完全一致，只取前一天 ──
// 生产 php-fpm UTC / MySQL CST，PHP 钟会差 8 小时，窗口计算全部交给 MySQL。
$winRow = $db->query(
    "SELECT DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 DAY), '%Y-%m-%d %H:%i:%s') AS ws,
            DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s') AS we"
)->fetch(PDO::FETCH_ASSOC);
$windowStart = (string)$winRow['ws'];
$windowEnd   = (string)$winRow['we'];

// ── 2. 查「昨天查过单」的微信客服会话（session_order_links），限定窗口 ──
$rows = $db->prepare(
    "SELECT session_id, order_no, room_no, MAX(created_at) AS link_time
       FROM session_order_links
      WHERE channel = 'wechat_kf'
        AND created_at >= ? AND created_at < ?
      GROUP BY session_id, order_no, room_no
      ORDER BY link_time DESC"
);
$rows->execute([$windowStart, $windowEnd]);
$links = $rows->fetchAll(PDO::FETCH_ASSOC);

if (!$links) {
    ok(['mode' => 'unissued', 'window_start' => $windowStart, 'window_end' => $windowEnd, 'list' => []]);
}

$sessionIds = array_values(array_unique(array_column($links, 'session_id')));
$ph = implode(',', array_fill(0, count($sessionIds), '?'));

// ── 2. 找出「已发卡」的 session（chat_logs 里有「已向客户发送云房卡」记录）──
$cardStmt = $db->prepare(
    "SELECT DISTINCT session_id FROM chat_logs
      WHERE session_id IN ($ph)
        AND content LIKE '已向客户发送云房卡%'"
);
$cardStmt->execute($sessionIds);
$cardSentSessions = [];
foreach ($cardStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $cardSentSessions[$r['session_id']] = true;
}

// ── 4. 取每个 session 在「昨天窗口内」的聊天记录 + external_userid（visitor_hash）──
// 与原接口一致：只返回昨天的聊天记录，不是全量；窗口锚 MySQL 钟。
$msgStmt = $db->prepare(
    "SELECT session_id, channel, role, content, created_at, visitor_hash
       FROM chat_logs
      WHERE session_id IN ($ph)
        AND created_at >= ? AND created_at < ?
      ORDER BY session_id, id ASC"
);
$msgStmt->execute(array_merge($sessionIds, [$windowStart, $windowEnd]));
$allMsgs = $msgStmt->fetchAll(PDO::FETCH_ASSOC);

$bySession = [];
$externalBySession = [];
foreach ($allMsgs as $m) {
    $sid = (string)$m['session_id'];
    $bySession[$sid][] = $m;
    // external_userid 取该 session 最近一条非空 visitor_hash
    $vh = trim((string)($m['visitor_hash'] ?? ''));
    if ($vh !== '' && strpos($vh, 'wm') === 0) {
        $externalBySession[$sid] = $vh;
    }
}

// ── 4. 组装未发卡客户（客户维度：一个 session = 一个微信客户 = 一条）──
// qa P0 口径：发卡事件只带 session_id 不带 order_no，无法按订单判定发卡；
// 因此判定与返回都按客户（session）粒度：该客户从未发过卡 → 未发卡客户，
// 一条里带他查过的所有订单号（房管据此认人/认房源）。避免"按 session 排除、按订单返回"的粒度错配。
const UNISSUED_MSG_LIMIT = 500;
$byCustomer = [];
$needExternal = [];
foreach ($links as $link) {
    $sid = (string)$link['session_id'];
    if (isset($cardSentSessions[$sid])) continue;      // 该客户发过卡 → 不是未发卡客户
    if (empty($bySession[$sid])) continue;              // 无聊天记录 → 跳过

    if (!isset($byCustomer[$sid])) {
        $byCustomer[$sid] = [
            'order_nos'  => [],
            'room_nos'   => [],
            'session_id' => $sid,
        ];
    }
    $on = (string)$link['order_no'];
    $rn = (string)$link['room_no'];
    if ($on !== '' && !in_array($on, $byCustomer[$sid]['order_nos'], true)) $byCustomer[$sid]['order_nos'][] = $on;
    if ($rn !== '' && !in_array($rn, $byCustomer[$sid]['room_nos'], true))  $byCustomer[$sid]['room_nos'][]  = $rn;
}

// qa P1：限制返回条数，防止窗口内全量 × 每会话 500 条消息 → 响应膨胀拖垮 php-fpm
// $byCustomer 按 $links 的 link_time DESC 顺序插入 → 这里取最近 N 个客户
const UNISSUED_LIST_LIMIT = 200;
$totalMatched = count($byCustomer);

$customers = [];
foreach ($byCustomer as $sid => $c) {
    if (count($customers) >= UNISSUED_LIST_LIMIT) break;
    $msgs = $bySession[$sid];
    $truncated = false;
    if (count($msgs) > UNISSUED_MSG_LIMIT) {
        $msgs = array_slice($msgs, 0, UNISSUED_MSG_LIMIT);
        $truncated = true;
    }
    $messages = [];
    foreach ($msgs as $m) {
        $messages[] = [
            'role'       => (string)$m['role'],
            'content'    => (string)$m['content'],
            'created_at' => (string)$m['created_at'],
        ];
    }
    $extId = (string)($externalBySession[$sid] ?? '');
    if ($extId !== '') $needExternal[$extId] = true;

    $customers[] = [
        'session_id'      => $sid,
        'order_nos'       => $c['order_nos'],   // 该客户查过的所有订单号
        'room_nos'        => $c['room_nos'],    // 对应房源号
        'channel'         => (string)($msgs[0]['channel'] ?? 'wechat_kf'),
        'external_userid' => $extId,
        'wechat_nickname' => '',   // 下面 batchget 填
        'wechat_avatar'   => '',   // 下面 batchget 填
        'last_time'       => (string)(end($msgs)['created_at'] ?? ''),
        'message_count'   => count($messages),
        'first_time'      => (string)($msgs[0]['created_at'] ?? ''),
        'truncated'       => $truncated,
        'messages'        => $messages,
    ];
}

// ── 5. 调企微 batchget 补微信昵称/头像（分批 100，fail-open）──
if ($needExternal) {
    require_once __DIR__ . '/wecom_kf_token.php';  // getAccessToken()/httpGet()，用 global $db
    $token = getAccessToken();
    if ($token) {
        // 自包含 POST helper（httpPostJson 在 wecom_kf.php，顶层会执行回调路由，不能 require）
        $batchGet = function (array $extIds) use ($token): array {
            $url = 'https://qyapi.weixin.qq.com/cgi-bin/kf/customer/batchget?access_token=' . urlencode($token);
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode([
                    'external_userid_list' => $extIds,
                    'need_enter_session_context' => 0,
                ], JSON_UNESCAPED_UNICODE),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            ]);
            $resp = curl_exec($ch);
            curl_close($ch);
            $d = json_decode($resp ?: '', true);
            return (is_array($d) && ($d['errcode'] ?? -1) === 0) ? ($d['customer_list'] ?? []) : [];
        };

        $extChunks = array_chunk(array_keys($needExternal), 100);
        $customerInfo = [];
        foreach ($extChunks as $chunk) {
            foreach ($batchGet($chunk) as $c) {
                $eid = (string)($c['external_userid'] ?? '');
                if ($eid !== '') {
                    $customerInfo[$eid] = [
                        'nickname' => (string)($c['nickname'] ?? ''),
                        'avatar'   => (string)($c['avatar'] ?? ''),
                    ];
                }
            }
        }
        foreach ($customers as &$cust) {
            $eid = $cust['external_userid'];
            if (isset($customerInfo[$eid])) {
                $cust['wechat_nickname'] = $customerInfo[$eid]['nickname'];
                $cust['wechat_avatar']   = $customerInfo[$eid]['avatar'];
            }
        }
        unset($cust);
    }
    // token 拿不到 / batchget 失败 → 昵称头像留空，整条照常返回（fail-open）
}

ok([
    'mode'         => 'unissued',
    'window_mode'  => 'recent',        // 昨天00:00 → 现在（与原接口一致）
    'window_start' => $windowStart,
    'window_end'   => $windowEnd,
    'total'        => count($customers),
    'total_matched'=> $totalMatched,   // 命中的客户总数（若 > total 说明被 200 上限截断）
    'list_limit'   => UNISSUED_LIST_LIMIT,
    'list'         => $customers,
]);
