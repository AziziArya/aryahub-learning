-- DB-backed rate limiting (no Redis on shared hosting). bucket = HMAC of (rule, client IP): raw IPs are never stored.
CREATE TABLE rate_limits (
  bucket       CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  window_start DATETIME NOT NULL,
  hits         INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (bucket, window_start),
  KEY idx_rate_window (window_start)
) {{T}};
