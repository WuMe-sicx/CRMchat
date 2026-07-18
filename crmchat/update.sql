
ALTER TABLE `eb_chat_service` ADD `is_app` TINYINT(1) NOT NULL DEFAULT '0' COMMENT '是否为APP登陆' AFTER `client_id`;

ALTER TABLE `eb_chat_user` ADD `remark_nickname` VARCHAR(100) NOT NULL DEFAULT '' COMMENT '备注昵称' AFTER `nickname`;

CREATE TABLE `eb_chat_auto_reply` (
  `id` int(10) NOT NULL AUTO_INCREMENT,
  `keyword` varchar(255) COLLATE utf8_unicode_ci NOT NULL DEFAULT '' COMMENT '关键词',
  `content` varchar(255) COLLATE utf8_unicode_ci NOT NULL COMMENT '内容',
  `user_id` int(10) NOT NULL DEFAULT '0' COMMENT '所属用户',
  `appid` varchar(64) COLLATE utf8_unicode_ci NOT NULL COMMENT '所属appid',
  `sort` INT(10) NOT NULL DEFAULT '0' COMMENT '排序,越靠前,越是能被自会回复到',
  `add_time` int(10) NOT NULL DEFAULT '0' COMMENT '添加时间',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci COMMENT='自动回复';

ALTER TABLE `eb_chat_service` ADD `auto_reply` TINYINT(1) NOT NULL DEFAULT '0' COMMENT '自动回复' AFTER `client_id`;
ALTER TABLE `eb_chat_service` ADD `is_backstage` TINYINT(1) NOT NULL DEFAULT '0' COMMENT '1=前台运行;0=后台运行' AFTER `auto_reply`;
ALTER TABLE `eb_chat_service` ADD `welcome_words` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '欢迎语' AFTER `auto_reply`;
ALTER TABLE `eb_chat_service_dialogue_record` ADD `is_send` TINYINT(1) NOT NULL DEFAULT '0' COMMENT '是否发送' AFTER `other`;

-- 2021/09/17新增
ALTER TABLE `eb_chat_service` ADD `update_time` int(10) NOT NULL DEFAULT '0' COMMENT '更新时间' AFTER `welcome_words`;
ALTER TABLE `eb_chat_service` ADD `ip` VARCHAR(50) NOT NULL DEFAULT '' COMMENT 'ip' AFTER `welcome_words`;


-- 2021/09/23新增
ALTER TABLE `eb_auxiliary` ADD `appid` VARCHAR(35) NOT NULL AFTER `binding_id`;

-- 2021/09/29新增
ALTER TABLE `eb_chat_user` ADD `online` TINYINT(1) NOT NULL DEFAULT '0' COMMENT '1=在线,0=离线' AFTER `sex`;
ALTER TABLE `eb_chat_user` ADD `version` varchar(30) NOT NULL DEFAULT '' COMMENT '版本号' AFTER `online`;

-- 2021/09/30新增
ALTER TABLE `eb_chat_service_record` ADD INDEX(`online`);
UPDATE `eb_chat_user` SET `online` = 1 WHERE `id` = (SELECT `user_id` FROM `eb_chat_service_record` WHERE `online` = 1);


-- 2021/10/21新增
ALTER TABLE `eb_chat_service_record` ADD `delete_time` INT(10) NULL DEFAULT NULL COMMENT '删除字段' AFTER `update_time`;

-- 2026/07/17新增(④期 #81 索引放行,DDL-only;出处 #45/#59/#60/#62/#63/#64)
-- 消息拉取 OR 的 user_id 分支(#59):与现有 to_uid 组成 index_merge union,(user_id,id) 兼容 id 游标翻页
ALTER TABLE `eb_chat_service_dialogue_record` ADD KEY `idx_user_id` (`user_id`,`id`);
-- 未读 COUNT per-pair 与全客服(#62):第三列 user_id 使 per-pair 未读成覆盖索引(#62 给出的备选列序)
ALTER TABLE `eb_chat_service_dialogue_record` ADD KEY `idx_to_user_type` (`to_user_id`,`type`,`user_id`);
-- 工作台会话/客户列表(#60):等值 user_id + update_time 有序,消除全表扫与 filesort
ALTER TABLE `eb_chat_service_record` ADD KEY `idx_user_update` (`user_id`,`update_time`);
-- 开会话 uid 查询 + 并发插重复用户 DB 兜底(#45/#63)。
-- fail-closed:若存在 (uid,appid) 重复组,ADD UNIQUE 将直接失败(非破坏,无数据损失)。
-- 此时不得盲目删行——重复行可能挂有消息/会话/标签/auxiliary 子记录,须先按 #45 把子记录
-- 重映射到保留行(建议保留最早 id,与现读路径胜者一致)再删重复行,然后重跑本句。
-- 参考去重语句(人工确认后执行):
--   DELETE a FROM `eb_chat_user` a JOIN `eb_chat_user` b ON a.`uid` = b.`uid` AND a.`appid` = b.`appid` AND a.`id` > b.`id`;
-- 本仓库各环境实测 0 重复组(2026/07/17),ADD UNIQUE 直接成功。
ALTER TABLE `eb_chat_user` ADD UNIQUE KEY `uni_uid_appid` (`uid`,`appid`);
-- 仪表盘 4×COUNT + 2×GROUP BY(#64)
ALTER TABLE `eb_chat_user` ADD KEY `idx_tourist_ctime` (`is_tourist`,`create_time`);
-- 转接查询命中 + 并发插重复绑定 DB 兜底(#45;列序按 #63:转接查询无 type 条件,binding_id 必须在前缀)。
-- 自动去重仅限 type=0(转接,本仓库唯一写入面,保留最新 id=最后一次转接生效;无子表按 auxiliary.id 引用)。
-- type=1/2(CRMEB 商城语义:商品-分类/优惠券-商品,天然一对多)本产品无写入代码;若历史库存在
-- 此类重复组,下方 ADD UNIQUE 将直接失败(fail-closed,非破坏)——须人工评估数据来源后处理,不得自动删。
DELETE a FROM `eb_auxiliary` a JOIN `eb_auxiliary` b ON a.`appid` = b.`appid` AND a.`binding_id` = b.`binding_id` AND a.`type` = b.`type` AND a.`id` < b.`id` WHERE a.`type` = 0;
ALTER TABLE `eb_auxiliary` ADD UNIQUE KEY `uni_appid_binding_type` (`appid`,`binding_id`,`type`);
-- 标签筛选反查(#60)
ALTER TABLE `eb_chat_user_label_assist` ADD KEY `idx_label_user` (`label_id`,`user_id`);
-- eb_system_log(#66)评估结论:不加。该表已有 KEY(admin_id)/KEY(add_time),组合索引仅省按管理员筛选页的
-- filesort,不值得给"每个 admin 请求必写一行"的表增加第四个二级索引。

-- 2026/07/18新增(④-③ 竞态票 #82,出处 #45)
-- 会话记录 get-then-save 竞态 DB 兜底:首条消息并发会在同一 (appid,user_id,to_user_id) 插两行(客服列表
-- 重复显示、未读/末条消息分裂)。ChatServiceRecordServices::saveRecord 恒定三列同传,无 to_user_id=0 调用方
-- (已核实全部调用点),故直接三列等值唯一约束,无需按列拆分处理"未分配"语义。
-- fail-closed:若存在重复组,ADD UNIQUE 将直接失败(非破坏,无数据损失)。此时不得自动删行——
-- 保留哪一行会丢失被删行的 message/update_time/mssage_num(会话摘要展示层内容;权威历史在
-- eb_chat_service_dialogue_record 不受影响,不丢),须人工核对后择一保留再删重复行,然后重跑本句。
-- 参考去重语句(人工确认后执行,保留每组 update_time 最新的一行):
--   DELETE a FROM `eb_chat_service_record` a JOIN `eb_chat_service_record` b
--     ON a.`appid` = b.`appid` AND a.`user_id` = b.`user_id` AND a.`to_user_id` = b.`to_user_id`
--     AND (a.`update_time` < b.`update_time` OR (a.`update_time` = b.`update_time` AND a.`id` < b.`id`));
-- 本地开发环境实测(2026/07/18)0 重复组,ADD UNIQUE 直接成功。
ALTER TABLE `eb_chat_service_record` ADD UNIQUE KEY `uni_appid_user_touser` (`appid`,`user_id`,`to_user_id`);
