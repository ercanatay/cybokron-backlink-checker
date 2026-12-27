-- Raised when the password changes; sessions with an older number are signed out.
ALTER TABLE users ADD COLUMN session_version INTEGER NOT NULL DEFAULT 0;
