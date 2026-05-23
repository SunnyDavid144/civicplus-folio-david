ALTER TABLE documents ADD COLUMN slug VARCHAR(255);
CREATE UNIQUE INDEX idx_documents_slug ON documents(slug);