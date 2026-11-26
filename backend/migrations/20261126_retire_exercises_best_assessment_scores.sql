-- Remove module exercises from active learning while preserving historical submissions and progress.
UPDATE learning_package_items
SET is_available = 0
WHERE item_kind = 'assignment' AND is_available <> 0;

-- Keep assessment attempt limits consistent at three for all configured assessments.
UPDATE external_assessment_settings SET max_attempts = 3 WHERE max_attempts <> 3;

-- Refresh already-issued certificate scores using each assessment's best completed attempt.
UPDATE external_student_certificates AS certificate
INNER JOIN (
    SELECT candidate.user_id, candidate.project_id,
           ROUND(AVG(COALESCE(best.best_score, 0)), 2) AS final_score
    FROM (
        SELECT certificate_source.user_id, certificate_source.project_id,
               setting.id AS setting_id
        FROM external_student_certificates AS certificate_source
        INNER JOIN (
            SELECT catalogue_project_id, MAX(version_number) AS version_number
            FROM learning_content_packages
            WHERE status = 'published'
            GROUP BY catalogue_project_id
        ) AS latest_package
            ON latest_package.catalogue_project_id = certificate_source.project_id
        INNER JOIN learning_content_packages AS package
            ON package.catalogue_project_id = latest_package.catalogue_project_id
           AND package.version_number = latest_package.version_number
           AND package.status = 'published'
        INNER JOIN learning_package_items AS item
            ON item.package_id = package.id
           AND item.item_kind = 'assessment'
           AND item.is_available = 1
           AND item.is_protected = 0
        INNER JOIN external_assessment_settings AS setting
            ON setting.project_id = certificate_source.project_id
           AND setting.stable_key = item.stable_key
    ) AS candidate
    LEFT JOIN (
        SELECT setting_id, user_id, MAX(score) AS best_score
        FROM external_assessment_attempts
        WHERE status NOT IN ('in_progress', 'closed')
        GROUP BY setting_id, user_id
    ) AS best
        ON best.setting_id = candidate.setting_id
       AND best.user_id = candidate.user_id
    GROUP BY candidate.user_id, candidate.project_id
) AS scores
    ON scores.user_id = certificate.user_id
   AND scores.project_id = certificate.project_id
SET certificate.final_score = scores.final_score;
