-- Files the administrator attaches to resources and assignments. The bytes live under storage/uploads (never web-served). Additive only.
CREATE TABLE content_files (
  id UUID NOT NULL,
  resource_id UUID NULL,
  assignment_id UUID NULL,
  original_name VARCHAR(200) NOT NULL,
  stored_name CHAR(32) NOT NULL,          -- random; the name on disk carries no extension
  extension VARCHAR(8) NOT NULL,
  mime VARCHAR(100) NOT NULL,
  size_bytes BIGINT UNSIGNED NOT NULL,
  uploaded_by UUID NOT NULL,
  created_at DATETIME(3) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_content_files_stored (stored_name),
  KEY idx_content_files_resource (resource_id),
  KEY idx_content_files_assignment (assignment_id),
  CONSTRAINT chk_content_files_owner CHECK ((resource_id IS NULL) <> (assignment_id IS NULL)),
  CONSTRAINT fk_cf_resource FOREIGN KEY (resource_id) REFERENCES resources(id),
  CONSTRAINT fk_cf_assignment FOREIGN KEY (assignment_id) REFERENCES assignments(id)
) {{T}};
