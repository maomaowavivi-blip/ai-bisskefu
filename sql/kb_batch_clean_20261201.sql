-- 2026-12-01 kb_entries 脏关键词批量清洗（苏鸣批准"修"）
-- 根因：kb_top200_v1.csv 导入串列——真关键词落在分类列/空格分隔，引擎只按半角逗号切词，全部失效。
-- 生产执行：bak_kbclean_20261201_073852/kb_all_before.json 为改前全表(150行)备份；变更明细 changes.txt 同目录。
-- A) 54 条 keywords 空格分隔 → 半角逗号（机械转换，词面未变）。可用以下语句复现（复现前须先恢复备份口径）：
--    UPDATE kb_entries SET keywords = REPLACE(keywords,' ',',') WHERE status=1 AND keywords LIKE '% %' AND keywords NOT LIKE '%,%';
--    （实际执行为逐行 trim+合并连续空格，明细见 changes.txt）
-- B) 10 条串位列重建：真关键词(已剔除泛词与2字裸词)或 question 回退：
UPDATE `kb_entries` SET `keywords` = '深夜到' WHERE `id` = 413; -- 晚上很晚到还能入住吗？
UPDATE `kb_entries` SET `keywords` = '这几天住一晚多少钱' WHERE `id` = 414; -- 这几天住一晚多少钱？
UPDATE `kb_entries` SET `keywords` = '可以开住宿发票吗' WHERE `id` = 430; -- 可以开住宿发票吗？
UPDATE `kb_entries` SET `keywords` = '押金是多少钱' WHERE `id` = 432; -- 押金是多少钱？
UPDATE `kb_entries` SET `keywords` = '订单费用具体包括什么' WHERE `id` = 436; -- 订单费用具体包括什么？
UPDATE `kb_entries` SET `keywords` = '房间物品损坏怎么赔' WHERE `id` = 440; -- 房间物品损坏怎么赔？
UPDATE `kb_entries` SET `keywords` = '可以点外卖吗' WHERE `id` = 457; -- 可以点外卖吗？
UPDATE `kb_entries` SET `keywords` = '房间可以加床吗' WHERE `id` = 480; -- 房间可以加床吗？
UPDATE `kb_entries` SET `keywords` = '取消订单会扣多少钱' WHERE `id` = 482; -- 取消订单会扣多少钱？
UPDATE `kb_entries` SET `keywords` = '延迟退房' WHERE `id` = 483; -- 我可以晚点退房吗？
-- C) 434 答案对齐业务口径（退押金=房管办理→管家电话，电话取自 agent.handoff.reply 配置快照）：
UPDATE `kb_entries` SET `answer` = '押金由房管核实退回，未收到押金的问题：\n请拨打电话联系管家：\n橙子：15676161693\n小雨：17677192204\n小莉：18577842171' WHERE `id` = 434;
-- 说明：B 组多数条目真关键词全是2字裸词(发票/赔偿/外卖/加床)，按"宁可少直答不可错直答"原则回退为 question 字面；
--       430(发票)482(取消)483(延迟退房) 语义在转人工词库 P2/P3 覆盖内，实际走向=管家电话，不受关键词影响。
