-- 2026-12-02 运营文案修正：429 停车场答案错别字（拼音输入 需→徐娅）
-- 生产已执行(update rows=1)，备份 /www/backup/aibisskefu/kb_copy_fix_20261202_045931/（行级+全表JSON）
-- "押金怎么交"话术"请在小程序内查看"经查为 YunfangkaCredentialWorkflow.php:24 代码硬编码、口径正确，未改。
UPDATE kb_entries
SET answer = '周边停车信息可在云房卡中查看；这边不提供固定停车位，需自费停车哦~具体收费标准咨询房管'
WHERE id = 429;
