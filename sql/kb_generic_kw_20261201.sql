-- 2026-12-01 泛词关键词剥除 + 答案剥HTML（v3.38 keywords 判定激活后的连带修复，苏鸣批准"修"）
-- 根因：v3.38 后关键词进入直答判定，候选按 id 升序先到先得 → 裸泛词(哪里/在哪/附近/是什么/城市名)劫持错误条目；
--       后台富文本答案带 <p> 标签，KB 直答链路不剥 HTML，会原样发给客人。
-- 生产备份：bak_kbgeneric_*/、bak_kbgeneric2_*/、bak_kbgeneric3_20261201_074758/kb_all_before.json(全表150行)
-- 泛词剥除清单(全局)：在哪里,怎么走,怎么去,是什么,怎么样,有多远,远不远,在哪,附近,哪里；定向剥除：361'南宁'、458'地址'
UPDATE `kb_entries` SET `keywords` = '宿家,宿家民宿,品牌,介绍,橙途'                 WHERE `id` = 360; -- 剥'是什么'
UPDATE `kb_entries` SET `keywords` = '区域,分布,地址范围'                           WHERE `id` = 361; -- 剥'哪里','南宁'(城市名劫持天气问句)
UPDATE `kb_entries` SET `keywords` = '地址,导航,路线'                               WHERE `id` = 391; -- 剥'怎么去','在哪'(保留507为主地址条目)
UPDATE `kb_entries` SET `keywords` = '好吃,餐厅,外卖'                               WHERE `id` = 399; -- 剥'附近'
UPDATE `kb_entries` SET `keywords` = '导航,路线'                                    WHERE `id` = 406; -- 剥'怎么走','附近'
UPDATE `kb_entries` SET `keywords` = '外卖,送货'                                    WHERE `id` = 458; -- 剥裸'地址'(防劫持地址问句)
UPDATE `kb_entries` SET `keywords` = '地址,位置'                                    WHERE `id` = 507; -- 剥'在哪里'
-- 答案剥HTML：27 条（<br>→换行、</p>→换行、strip_tags、实体解码），复现条件 WHERE answer LIKE '%<p%' OR '%<br%' OR '%<span%' OR '%<strong%'；逐行明细见 bak_kbgeneric3_*/
-- 验证：生产14句+10句+8句模拟全对；regression_chat --core 9 PASS 0 FAIL。
-- 运营内容问题(未擅改，待运营修)：id 停车类答案含错别字"徐娅自费停车"(疑为"需自费停车")。
