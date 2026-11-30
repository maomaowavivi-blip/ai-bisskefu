VERDICT: PASS WITH RISKS

# QA 验收报告

## 元信息

| 项 | 值 |
|---|---|
| 项目路径 | /Users/smiler/Documents/GitHub/ai-bisskefu |
| Commit | 本轮改动**未提交**（工作区脏改动），HEAD=ad4ffa9 (v3.37.2 docs) |
| 分支 | main |
| 本轮改动范围 | v3.37.4 老模式加 wechat_nickname/wechat_avatar；新增 api/wecom_customer_profile.php；改 api/openapi_room_chats.php、api/openapi_unissued_impl.php |
| 验收时间 | 2026-11-30 |
| QA 环境 | 本地 MAMP PHP 8.3.30 + 本地 MySQL(aibisskefu_com)，PHP 内置服务器 127.0.0.1:8899，真实 HTTP |

## 版本核对

- `git status --short`：`M api/openapi_room_chats.php`、`M api/openapi_unissued_impl.php`、`?? api/wecom_customer_profile.php`、`??` 蓝图等 4 个文档。
- 与派单一致：✅ 三个改动文件与派单清单一致。
- ⚠️ 改动**未 commit**，审查基于工作区 `git diff HEAD`。合入前需 commit（铁律六步：改码→审计→上传→推 Git）。

## 验收标准来源

- ✅ 项目蓝图 `.trae/documents/v3.37.4-oldmode-avatar-blueprint.md`（含「安全垫 QA 硬基线」）
- ✅ 派单描述（6 项重点审查）
- 协作契约：派单**未声明流水线模式/ARTIFACT_DIR**，故入口门禁与 `VERDICT:` 首行非强制；本报告仍按惯例给首行 VERDICT。

## 复测记录

| # | 验收标准 | 测试方法 | 执行命令/操作 | 原始输出（关键） | 结论 |
|---|----------|----------|---------------|---------------------|------|
| 1 | php -l 三文件 | 语法检查 | `php -l` ×3 | No syntax errors detected ×3 | ✅ |
| 2 | 入口门禁 ACCEPT.sh | 回归门禁 | `bash ACCEPT.sh` | ALL PASS（v3.35 安全垫逐字节一致） | ✅（见 P3：未覆盖本轮 3 文件） |
| 3 | 安全垫·旧字段顺序逐字不变 | 真实 HTTP + JSON key 序断言 | POST 老模式 `order_nos=[123456789] date=2026-11-29` | `KEY_ORDER: order_no,room_no,session_id,channel,message_count,first_time,last_time,truncated,messages,wechat_nickname,wechat_avatar`；`ORDER_MATCH_EXPECTED=YES` | ✅ |
| 4 | 安全垫·messages 不被污染 | 同上读 messages[0] keys | 读 `$f['messages'][0]` | `MSG_KEYS: role,content,created_at`；`visitor_hash` 未泄漏 | ✅ |
| 5 | 安全垫·旧字段值完好 | 同上 | 读 list[0] | msg_count=2 first/last 正常 trunc=false；HTTP=200 code=0 | ✅ |
| 6 | fail-open 新字段留空 | 同上（本地无 wm 数据） | 读 wechat_nickname/avatar | `nickname=[] avatar=[]` | ✅ |
| 7 | 鉴权不变（401/403/405） | 真实 HTTP 负例 | 无 key / 坏 key / GET | 401 / `{"code":403,"msg":"API密钥无效"}` / 405 | ✅ |
| 8 | unissued 模式回归（端点/路由通） | 真实 HTTP | POST `{mode:"unissued"}` | HTTP=200 code=0 list=0（本地窗口内无 wechat_kf 数据，正常空） | ✅（形状通；成功回填见未覆盖项） |
| 9 | 公共函数自包含、不触发 wecom_kf 路由 | 代码审查 + ACCEPT.sh token 契约 | grep/ACCEPT.sh 步骤3 | wecom_kf_token.php 自含 httpGet/wecom_kf_log/getAccessToken；POST helper 自包含 | ✅ |
| 10 | visitor_hash 列存在 / session_id 非数字 | 查 schema + 实库 | init.sql + `COUNT` 查询 | `visitor_hash varchar(64) NOT NULL DEFAULT ''`（无 500 风险）；numeric_session_rows=0（无 int-key cast 串号风险） | ✅ |

## 逐条回答 6 项重点审查

1. **安全垫·旧字段逐字不变**：✅ 实证。messages 由显式字段（role/content/created_at）重建，SELECT 多取 visitor_hash 不进 messages 对象；list 项 9 旧字段顺序与取值逐字不变，2 新字段仅末尾追加。HTTP 端到端 KEY_ORDER 与预期数组完全相等。

2. **公共函数抽取是否引入行为差异**：✅ 无差异。`fetchWechatProfiles` 与原 unissued 内联闭包逐项一致（URL、`need_enter_session_context=0`、`CURLOPT_TIMEOUT=15`、`JSON_UNESCAPED_UNICODE`、`errcode===0` 判定、分批 100、nickname/avatar 映射）；新增 `array_unique/array_filter(strlen)` + `function_exists` 守卫属防御性超集，不改 happy path。unissued 调用方回填循环与改动前逐字相同。

3. **session_id 找回 external_userid / 串号**：✅ 正确。`$externalBySession` 以 session_id(string) 为键，每 session 一个 eid；一 session 绑多订单 → 多条 list 项共享同一 sid → 取同一 eid → 同一昵称头像（同一微信客户，语义正确，不串号）。session_id 非纯数字（已验），两侧键转换一致，无 int-key 冲突。本地无多订单数据，此项为代码论证（见未覆盖项）。

4. **visitor_hash 提取口径**：✅ 两模式完全一致（均取 id ASC 下最近一条非空、`strpos('wm')===0`）。取「最近一条」合理（session 内访客同人，规避早期空值）。P3 观察：若某 session 内 visitor_hash 中途变更（换设备/合并），静默取最新——非 bug。

5. **安全/越权/注入/空值**：✅。鉴权块在新代码之上且未改；全部 SQL 用 prepare + IN 占位符；eid 取自 DB 非用户输入；`visitor_hash ?? ''` + trim + `strpos` 前置 `!== ''` 守卫，空/NULL 安全；`require_once wecom_customer_profile.php` 惰性（仅 `$needExternal` 非空时），无 wm 时零外呼。

6. **生产风险**：见 P2（见下）。

## 发现

### [P2] 老模式热路径新增同步外呼（企微 batchget），把 WeCom 延迟耦合进房管日常查询
- **严重程度**：P2（真实问题，可上线，但有明确降级风险）
- **分类**：本轮引入
- **复现步骤**：房管打开老模式（默认 `mode` 不传）查询，窗口内存在 wm visitor_hash → 请求内同步 curl 调 `kf/customer/batchget`。
- **预期结果**：老模式此前为纯 DB 查询（快），不因外部 API 阻塞。
- **实际结果**：现在每次老模式查询若含 wm 客户，会同步等待企微 API（15s/批超时；≤200 去重 eid → ≤2 批 → 最坏 ~30s）。fail-open 不 500，但**会占用 php-fpm worker**；WeCom 抖动/超时时，房管高频打开页面会拖慢响应、耗尽 worker。unissued 早已外呼但属低频；老模式是高频主路径，风险被放大。
- **证据**：diff 显示 require+`fetchWechatProfiles` 在组装后内联执行；`fetchWechatProfiles` 内 `curl` `CURLOPT_TIMEOUT=15`；本地实测该调用同步发生（fail-open 仍走完外呼）。
- **复现率**：必现（有 wm 客户时）
- **根因**：已确认 — 老模式此前无外部 HTTP，本轮把 unissued 的同步外呼复制到高流量老路径。
- **影响范围**：房管老模式查询接口；仅当窗口内存在 wm visitor_hash。
- **缓解现状**：已有 15s 超时封顶 + 分批 100 + 惰性 require（无 wm 时零外呼），属可接受上线范围。
- **修复建议**：可考虑对老模式下调超时（如 5s）、结果短 TTL 缓存，或改异步；不阻断本轮。

### [P3] 入口门禁 ACCEPT.sh 未覆盖本轮三个改动文件
- **严重程度**：P3
- **分类**：旧债（门禁脚本随版本未同步）
- **复现步骤**：读 `ACCEPT.sh` 步骤1 lint 列表（9 文件）+ 步骤2 单测列表。
- **实际结果**：`openapi_room_chats.php`/`openapi_unissued_impl.php`/`wecom_customer_profile.php` **不在** lint/测试列表；安全垫逐字节比对仅覆盖 `chat.php` 查单回复，不含房管老模式响应形状。本轮改动在标准门禁下**无自动回归**。
- **修复建议**：把三文件加入 ACCEPT.sh 的 php -l 列表；如要锁老模式响应形状，加一条老模式字段序/形状断言用例。

## 未覆盖项

1. **回填成功路径（真实昵称/头像出现）未本地实证**：本地库 wm visitor_hash=0 且 corp_secret 过期（gettoken 40001）→ 本地只能验 fail-open 留空。成功回填代码与生产已实测的 unissued 回填逐字一致、且经代码审查，但本轮目标（真实头像昵称）须在**生产抽检一次**（与 skill 一致：企微 batchget 成功分支只能生产验）。
2. **一 session 绑多订单的串号**：本地无此类数据（`no_multi_order_sessions`），串号结论基于代码论证，未用真实多订单数据端到端复现。

## 最终状态

**PASS WITH RISKS**

理由：安全垫（旧字段逐字不变 + 新字段末尾追加 + messages 不污染 + fail-open）已用真实 HTTP 实证通过；鉴权 401/403/405 不变；公共函数抽取与原 unissued 闭包逐项无差异；visitor_hash/session 口径一致、无注入/无 int-key 串号风险、visitor_hash 列存在无 500。无 P0/P1。风险：(P2) 老模式热路径新增同步企微外呼，WeCom 抖动会拖慢房管高频查询（有超时封顶，可接受上线）；(P3) 标准门禁未覆盖本轮文件。另需生产抽检一次确认成功回填（本轮目标）。建议合入前 commit（当前为未提交工作区改动）。

## 自验证清单

- [x] 每条结论都有对应实际执行证据（HTTP/php-l/grep/DB 查询）
- [x] 未实际执行的测试未写入"已通过"（成功回填列未覆盖项）
- [x] 无 FAIL 项；负例均符合预期（401/403/405）
- [x] 新旧问题已区分（P2 本轮引入 / P3 旧债）
- [x] 报告中无编造内容（KEY_ORDER、HTTP 码、wm_rows=0 均为实测输出）
- [x] 高风险面（鉴权/外呼/响应形状）已加密测试
