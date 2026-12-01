-- Backfill a Member Registration activity for active members who have none.
--
-- member_registration is worth 10 points (point_system_configs, global config).
-- Most members in this gap already have that +10 on an unlinked point_logs row
-- ("New member registration"). Those rows are attached to the new activity and
-- the wallet is left unchanged. Members with no registration point log get one
-- new +10 log, and both users.total_points and users.lifetime_points increase
-- by that amount (raw inserts do not fire the PointLog model hook).
--
-- Safe to re-run: members who already have a registration activity are skipped,
-- and points are inserted only when that member has no positive registration log.
--
-- point_logs.awarded_at is ON UPDATE CURRENT_TIMESTAMP. Linking an existing log
-- sets awarded_at = awarded_at so the original award time is kept.
--
-- Some clients (MySQL Workbench, mysql --safe-updates) block UPDATEs that do not
-- filter on a key column. This turns that check off for this session only.

USE db_hopevillage;

SET SESSION sql_safe_updates = 0;

DROP PROCEDURE IF EXISTS backfill_member_registration_activities;

DELIMITER $$

CREATE PROCEDURE backfill_member_registration_activities()
BEGIN
    DECLARE v_activity_type_id BIGINT UNSIGNED;
    DECLARE v_config_id BIGINT UNSIGNED;
    DECLARE v_points INT;
    DECLARE v_targets INT DEFAULT 0;
    DECLARE v_to_link INT DEFAULT 0;
    DECLARE v_to_award INT DEFAULT 0;
    DECLARE v_duplicate_positive_logs INT DEFAULT 0;
    DECLARE v_positive_log_already_linked INT DEFAULT 0;
    DECLARE v_activities_inserted INT DEFAULT 0;
    DECLARE v_logs_linked INT DEFAULT 0;
    DECLARE v_logs_inserted INT DEFAULT 0;
    DECLARE v_wallets_updated INT DEFAULT 0;
    DECLARE v_still_missing INT DEFAULT 0;
    DECLARE v_duplicate_backfill INT DEFAULT 0;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    SELECT id
    INTO v_activity_type_id
    FROM activity_types
    WHERE name = 'member_registration'
    LIMIT 1;

    SELECT id, points
    INTO v_config_id, v_points
    FROM point_system_configs
    WHERE activity_type_id = v_activity_type_id
      AND location_id IS NULL
      AND amenity_id IS NULL
      AND is_active = 1
    ORDER BY id
    LIMIT 1;

    IF v_activity_type_id IS NULL OR v_config_id IS NULL THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'member_registration activity type or active global point config was not found';
    END IF;

    IF v_points <> 10 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'member_registration point config is not 10; aborting so wallets are not awarded a different amount';
    END IF;

    START TRANSACTION;

    DROP TEMPORARY TABLE IF EXISTS tmp_missing_registration;
    CREATE TEMPORARY TABLE tmp_missing_registration AS
    SELECT
        u.id AS user_id,
        u.qr_code,
        u.created_at AS user_created_at,
        (
            SELECT pl.id
            FROM point_logs pl
            WHERE pl.user_id = u.id
              AND pl.activity_type_id = v_activity_type_id
              AND pl.points > 0
              AND pl.member_activity_id IS NULL
            ORDER BY pl.id
            LIMIT 1
        ) AS existing_point_log_id,
        (
            SELECT pl.awarded_at
            FROM point_logs pl
            WHERE pl.user_id = u.id
              AND pl.activity_type_id = v_activity_type_id
              AND pl.points > 0
              AND pl.member_activity_id IS NULL
            ORDER BY pl.id
            LIMIT 1
        ) AS existing_awarded_at
    FROM users u
    WHERE u.user_type = 'member'
      AND u.deleted_at IS NULL
      AND NOT EXISTS (
          SELECT 1
          FROM member_activities ma
          WHERE ma.user_id = u.id
            AND ma.activity_type_id = v_activity_type_id
      );

    SELECT COUNT(*) INTO v_targets FROM tmp_missing_registration;
    SELECT COUNT(*) INTO v_to_link FROM tmp_missing_registration WHERE existing_point_log_id IS NOT NULL;
    SELECT COUNT(*) INTO v_to_award FROM tmp_missing_registration WHERE existing_point_log_id IS NULL;

    UPDATE users u
    INNER JOIN tmp_missing_registration t ON t.user_id = u.id
    SET u.updated_at = u.updated_at;

    SELECT COUNT(*)
    INTO v_duplicate_positive_logs
    FROM (
        SELECT pl.user_id
        FROM point_logs pl
        INNER JOIN tmp_missing_registration t ON t.user_id = pl.user_id
        WHERE pl.activity_type_id = v_activity_type_id
          AND pl.points > 0
        GROUP BY pl.user_id
        HAVING COUNT(*) > 1
    ) duplicates;

    IF v_duplicate_positive_logs > 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'A target member has more than one positive member_registration point log; aborting to avoid a double award';
    END IF;

    SELECT COUNT(*)
    INTO v_positive_log_already_linked
    FROM tmp_missing_registration t
    WHERE t.existing_point_log_id IS NULL
      AND EXISTS (
          SELECT 1
          FROM point_logs pl
          WHERE pl.user_id = t.user_id
            AND pl.activity_type_id = v_activity_type_id
            AND pl.points > 0
      );

    IF v_positive_log_already_linked > 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'A target member already has registration points linked to another activity; aborting to avoid a double award';
    END IF;

    INSERT INTO member_activities (
        user_id,
        activity_type_id,
        location_id,
        amenity_id,
        event_id,
        activity_time,
        description,
        metadata,
        created_at,
        updated_at
    )
    SELECT
        t.user_id,
        v_activity_type_id,
        1,
        NULL,
        NULL,
        COALESCE(t.existing_awarded_at, t.user_created_at, NOW()),
        'Member account created.',
        JSON_OBJECT(
            'qr_code', t.qr_code,
            'scanned_at', DATE_FORMAT(
                COALESCE(t.existing_awarded_at, t.user_created_at, NOW()),
                '%Y-%m-%dT%H:%i:%s+08:00'
            ),
            'access_type', 'browser_application',
            'device_info', 'mobile_device',
            'location_code', 1,
            'backfilled', CAST('true' AS JSON)
        ),
        COALESCE(t.existing_awarded_at, t.user_created_at, NOW()),
        NOW()
    FROM tmp_missing_registration t
    WHERE NOT EXISTS (
        SELECT 1
        FROM member_activities ma
        WHERE ma.user_id = t.user_id
          AND ma.activity_type_id = v_activity_type_id
    );

    SET v_activities_inserted = ROW_COUNT();

    UPDATE point_logs pl
    INNER JOIN tmp_missing_registration t ON t.existing_point_log_id = pl.id
    INNER JOIN member_activities ma
        ON ma.user_id = t.user_id
       AND ma.activity_type_id = v_activity_type_id
       AND JSON_UNQUOTE(JSON_EXTRACT(ma.metadata, '$.backfilled')) = 'true'
    SET
        pl.member_activity_id = ma.id,
        pl.awarded_at = pl.awarded_at
    WHERE pl.member_activity_id IS NULL
      AND pl.points > 0;

    SET v_logs_linked = ROW_COUNT();

    INSERT INTO point_logs (
        user_id,
        member_activity_id,
        point_system_config_id,
        activity_type_id,
        location_id,
        amenity_id,
        points,
        description,
        awarded_at,
        created_at,
        updated_at
    )
    SELECT
        t.user_id,
        ma.id,
        v_config_id,
        v_activity_type_id,
        NULL,
        NULL,
        v_points,
        'Member account created',
        COALESCE(t.user_created_at, NOW()),
        COALESCE(t.user_created_at, NOW()),
        NOW()
    FROM tmp_missing_registration t
    INNER JOIN member_activities ma
        ON ma.user_id = t.user_id
       AND ma.activity_type_id = v_activity_type_id
       AND JSON_UNQUOTE(JSON_EXTRACT(ma.metadata, '$.backfilled')) = 'true'
    WHERE t.existing_point_log_id IS NULL
      AND NOT EXISTS (
          SELECT 1
          FROM point_logs pl
          WHERE pl.user_id = t.user_id
            AND pl.activity_type_id = v_activity_type_id
            AND pl.points > 0
      );

    SET v_logs_inserted = ROW_COUNT();

    UPDATE users u
    INNER JOIN tmp_missing_registration t ON t.user_id = u.id
    SET
        u.total_points = u.total_points + v_points,
        u.lifetime_points = u.lifetime_points + v_points
    WHERE t.existing_point_log_id IS NULL;

    SET v_wallets_updated = ROW_COUNT();

    IF v_activities_inserted <> v_targets
        OR v_logs_linked <> v_to_link
        OR v_logs_inserted <> v_to_award
        OR v_wallets_updated <> v_to_award THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Backfill row counts did not match the target members; transaction rolled back';
    END IF;

    SELECT COUNT(*)
    INTO v_still_missing
    FROM users u
    WHERE u.user_type = 'member'
      AND u.deleted_at IS NULL
      AND NOT EXISTS (
          SELECT 1
          FROM member_activities ma
          INNER JOIN point_logs pl ON pl.member_activity_id = ma.id
          WHERE ma.user_id = u.id
            AND ma.activity_type_id = v_activity_type_id
            AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(ma.metadata, '$.status')), '') <> 'void'
            AND pl.points > 0
      );

    SELECT COUNT(*)
    INTO v_duplicate_backfill
    FROM (
        SELECT ma.user_id
        FROM member_activities ma
        WHERE ma.activity_type_id = v_activity_type_id
          AND JSON_UNQUOTE(JSON_EXTRACT(ma.metadata, '$.backfilled')) = 'true'
        GROUP BY ma.user_id
        HAVING COUNT(*) > 1
    ) duplicates;

    IF v_still_missing <> 0 OR v_duplicate_backfill <> 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Verification failed: a member is still missing registration points, or a backfill activity was duplicated';
    END IF;

    COMMIT;

    SELECT
        v_targets AS members_backfilled,
        v_to_link AS existing_point_logs_linked,
        v_to_award AS new_point_logs_and_wallets,
        v_points AS points_each,
        v_activities_inserted AS activities_inserted,
        v_logs_linked AS point_logs_linked,
        v_logs_inserted AS point_logs_inserted,
        v_wallets_updated AS wallets_increased,
        v_still_missing AS members_still_missing_registration_with_points;
END$$

DELIMITER;

CALL backfill_member_registration_activities ();

DROP PROCEDURE IF EXISTS backfill_member_registration_activities;