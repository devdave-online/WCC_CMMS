-- 0051 - People & Competence: training documents become WORK INSTRUCTIONS; PDF documents are dropped
-- (David, 2026-10-01: "lets ditch the pdf form upload, and lets rework the FORM creator into something more
-- professional" - a work-instruction builder with photos in steps, safety callouts, PPE/tools/parts and a
-- print/PDF export; old PDFs dropped entirely).
--
-- A version's content is JSON (inc/pcm_wi.php pcm_wi_parse): a purpose, the PPE, tools and parts it
-- needs, and sections of numbered steps - each with its instruction, key points, the reason why, an optional
-- Warning/Caution/Note and an optional photo. Photos are rows here, one per version that shows them (a revision
-- copies its parent's rows; the file is shared), stored in uploads/pcm_docs (deny-all) and served only through
-- _pcm/doc_image.php. A signature's content fingerprint covers each photo's sha256.
--
-- A PDF version can only exist here by migration from DTMS (0050). It becomes a work instruction whose one step
-- says the PDF was not carried over - kept as a record, never silently gone.

CREATE TABLE IF NOT EXISTS pcm_doc_images (
    image_id    INT          NOT NULL AUTO_INCREMENT,
    version_id  INT          NOT NULL,
    file        VARCHAR(80)  NOT NULL,                  -- random name in uploads/pcm_docs; shared by the versions that copied it
    sha256      CHAR(64)     NOT NULL,
    mime        VARCHAR(40)  NOT NULL,
    bytes       INT          NOT NULL,
    created_by  INT          NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (image_id),
    KEY idx_pcm_dimg_ver (version_id),
    KEY idx_pcm_dimg_file (file),
    CONSTRAINT fk_pcm_dimg_ver FOREIGN KEY (version_id) REFERENCES pcm_doc_versions (version_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- a PDF from DTMS becomes a one-step work instruction that says so (and names the file)
UPDATE pcm_doc_versions
   SET content = JSON_OBJECT('wi', 1, 'purpose', '', 'ppe', JSON_ARRAY(), 'tools', JSON_ARRAY(), 'parts', JSON_ARRAY(),
                             'sections', JSON_ARRAY(JSON_OBJECT('title', '', 'steps', JSON_ARRAY(JSON_OBJECT(
                                 'text', CONCAT('This document was a PDF in DTMS (', COALESCE(SUBSTRING_INDEX(file_name, '/', -1), '?'),
                                                '). The file was not carried over: write its steps here.'),
                                 'key_points', JSON_ARRAY(), 'reasons', JSON_ARRAY(), 'callout', NULL, 'image', NULL))))),
       content_hash = NULL
 WHERE body_kind = 'pdf';

ALTER TABLE pcm_doc_versions DROP COLUMN IF EXISTS body_kind;
ALTER TABLE pcm_doc_versions DROP COLUMN IF EXISTS file_name;
ALTER TABLE pcm_doc_versions DROP COLUMN IF EXISTS file_sha256;
