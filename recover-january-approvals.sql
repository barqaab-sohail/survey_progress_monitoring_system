-- MySQL / MariaDB, January 1, 2027 engineering draft reset only.
-- Run the whole file together. Preview first. Back up before enabling writes.
SET @apply_recovery = 0;
START TRANSACTION;
SELECT id, survey_status, revision, updated_at
FROM mdb_workflow_batches
WHERE id IN (61,69,79,80,82,83,93,94,99,139,140,147,173,210,216,218,227,229,236)
ORDER BY id FOR UPDATE;

DROP TEMPORARY TABLE IF EXISTS january_approval_candidates;
CREATE TEMPORARY TABLE january_approval_candidates AS
SELECT b.id AS batch_id, b.revision AS reset_revision, b.updated_at AS reset_at,
       r.id AS approved_revision_id, d.decided_by AS verifier_id,
       -- Local historical rows show a 10-hour difference between audit JSON and stored survey_verified_at.
       DATE_ADD(STR_TO_DATE(LEFT(JSON_UNQUOTE(JSON_EXTRACT(a.new_values,
           '$.survey_verified_at')), 19), '%Y-%m-%dT%H:%i:%s'), INTERVAL 10 HOUR) AS verified_at,
       d.comments AS original_remarks
FROM mdb_workflow_batches b
JOIN mdb_workflow_configurations c ON c.project_id = b.project_id AND c.id = 1
JOIN mdb_workflow_revisions r ON r.batch_id = b.id AND r.number = b.revision - 1
JOIN mdb_workflow_decisions d ON d.batch_id = b.id AND d.revision_id = r.id
JOIN audit_logs a ON a.auditable_id = b.id AND a.auditable_type LIKE '%SurveyBatch'
    AND a.action = 'mdb.survey_approve'
    AND JSON_UNQUOTE(JSON_EXTRACT(a.new_values, '$.approved_revision_id')) = r.id
    AND a.user_id = d.decided_by
WHERE b.id IN (61,69,79,80,82,83,93,94,99,139,140,147,173,210,216,218,227,229,236)
  AND b.staged_workflow = 1 AND b.survey_status = 'returned' AND b.status = 'draft'
  AND b.approved_revision_id IS NULL AND b.survey_verifier_id IS NULL
  AND b.updated_at >= '2027-01-01 21:40:30' AND b.updated_at < '2027-01-01 21:40:32'
  AND b.survey_remarks LIKE 'Approval was invalidated because%'
  AND JSON_UNQUOTE(JSON_EXTRACT(a.new_values, '$.revision')) = r.number
  AND d.decision = 'approve' AND a.created_at < '2027-01-01 21:40:30'
  AND JSON_UNQUOTE(JSON_EXTRACT(a.new_values, '$.survey_status')) = 'approved'
  AND JSON_UNQUOTE(JSON_EXTRACT(d.validation, '$.approved_transformers')) > 0
  AND JSON_EXTRACT(d.validation, '$.approved_transformers') = JSON_EXTRACT(d.validation, '$.total_transformers')
  AND NOT EXISTS (SELECT 1 FROM mdb_workflow_revisions later
                  WHERE later.batch_id = b.id AND later.number > r.number)
  AND NOT EXISTS (SELECT 1 FROM mdb_workflow_decisions later
                  WHERE later.batch_id = b.id AND later.id > d.id)
  AND EXISTS (SELECT 1 FROM audit_logs e WHERE e.action = 'mdb.configuration_draft_saved'
              AND e.auditable_id = c.id AND e.user_id = 1 AND e.created_at = '2027-01-01 21:40:31');

SELECT * FROM january_approval_candidates ORDER BY batch_id;
SELECT COUNT(*) = 19 AND COUNT(DISTINCT batch_id) = 19 AND COUNT(verified_at) = 19
INTO @all_matched FROM january_approval_candidates;

UPDATE mdb_workflow_batches b
JOIN january_approval_candidates x ON x.batch_id = b.id
SET b.status = 'approved', b.survey_status = 'approved',
    b.approved_revision_id = x.approved_revision_id,
    b.survey_verifier_id = x.verifier_id, b.survey_verified_at = x.verified_at,
    b.survey_remarks = x.original_remarks, b.revision = x.reset_revision - 1,
    b.updated_at = NOW()
WHERE @apply_recovery = 1 AND @all_matched = 1
  AND b.revision = x.reset_revision AND b.updated_at = x.reset_at
  AND b.survey_status = 'returned' AND b.status = 'draft' AND b.approved_revision_id IS NULL;

SELECT ROW_COUNT() AS restored_batches, @all_matched AS all_19_matched;
DROP TEMPORARY TABLE january_approval_candidates;
COMMIT;
