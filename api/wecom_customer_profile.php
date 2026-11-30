<?php
// api/wecom_customer_profile.php
// 企微「客服客户资料」批量查询：external_userid -> 微信昵称/头像
// 供 openapi_room_chats.php（老模式）与 openapi_unissued_impl.php（unissued 模式）共用。
// 硬限制：企微 batchget 只返回 48h 内有会话的客户，超时的查不到 → 调用方字段留空（预期降级）。

/**
 * 批量取微信客户昵称/头像。
 * @param array $extIds external_userid 列表（wm 开头）
 * @return array [external_userid => ['nickname'=>string, 'avatar'=>string]]
 * 说明：任何失败（token 拿不到/网络错/errcode≠0/部分查不到）都 fail-open，
 *       只返回查到的，缺的不出现在结果里，由调用方保留空串默认值。
 */
function fetchWechatProfiles(array $extIds): array {
    $extIds = array_values(array_unique(array_filter($extIds, 'strlen')));
    if (!$extIds) return [];

    require_once __DIR__ . '/wecom_kf_token.php';  // getAccessToken()，用 global $db
    if (!function_exists('getAccessToken')) return [];
    $token = getAccessToken();
    if (!$token) return [];

    // POST helper 自包含：httpPostJson 在 wecom_kf.php 顶层会执行回调路由，不能 require。
    $batchGet = function (array $ids) use ($token): array {
        $url = 'https://qyapi.weixin.qq.com/cgi-bin/kf/customer/batchget?access_token=' . urlencode($token);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode([
                'external_userid_list' => $ids,
                'need_enter_session_context' => 0,
            ], JSON_UNESCAPED_UNICODE),
            CURLOPT_RETURNTRANSFER => true,
            // 老模式是房管高频路径：企微正常几百毫秒返回，超时压到 5s，抖动时最坏 10s（2批），
            // 避免长时间占住 php-fpm worker。fail-open 保证拿不到只留空、不报错。
            CURLOPT_TIMEOUT => 5,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        ]);
        $resp = curl_exec($ch);
        curl_close($ch);
        $d = json_decode($resp ?: '', true);
        return (is_array($d) && ($d['errcode'] ?? -1) === 0) ? ($d['customer_list'] ?? []) : [];
    };

    $profiles = [];
    foreach (array_chunk($extIds, 100) as $chunk) {
        foreach ($batchGet($chunk) as $c) {
            $eid = (string)($c['external_userid'] ?? '');
            if ($eid !== '') {
                $profiles[$eid] = [
                    'nickname' => (string)($c['nickname'] ?? ''),
                    'avatar'   => (string)($c['avatar'] ?? ''),
                ];
            }
        }
    }
    return $profiles;
}
