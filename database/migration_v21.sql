-- ============================================================
--  NexVest — Migration v21
--  Multi-level referral commissions (OFF by default).
--
--  • referrals.level — 1 = direct referral (all existing rows),
--    2+ = the people your referrals bring in, up to 5 levels.
--  • Settings: referral_levels (1 = direct only, the current
--    behaviour) and a commission rate for levels 2–5.
--
--  Nothing changes until an admin raises "Referral levels" in
--  Admin → Settings → Referral Settings.
--  Run once in phpMyAdmin against the live database,
--  BEFORE uploading the new code.
-- ============================================================

ALTER TABLE `referrals`
  ADD COLUMN `level` TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER `referred_id`,
  ADD KEY `idx_ref_level` (`referrer_id`, `level`);

INSERT IGNORE INTO `platform_settings` (`setting_key`, `setting_value`, `setting_group`) VALUES
 ('referral_levels',  '1',   'referrals'),
 ('referral_rate_l2', '2',   'referrals'),
 ('referral_rate_l3', '1',   'referrals'),
 ('referral_rate_l4', '0.5', 'referrals'),
 ('referral_rate_l5', '0.5', 'referrals');
