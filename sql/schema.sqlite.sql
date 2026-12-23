CREATE TABLE IF NOT EXISTS users (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL,
  email TEXT NOT NULL UNIQUE,
  password_hash TEXT NOT NULL,
  role TEXT NOT NULL DEFAULT 'member',
  slack_id TEXT NULL,
  active INTEGER NOT NULL DEFAULT 1,
  must_change_password INTEGER NOT NULL DEFAULT 0,
  family_share_off INTEGER NOT NULL DEFAULT 0,
  family_share_tags TEXT NOT NULL DEFAULT '',
  prefs TEXT NOT NULL DEFAULT '',
  last_login_at TEXT NULL,
  last_seen_at TEXT NULL,
  family_of INTEGER NULL,
  private_name TEXT NOT NULL DEFAULT '',
  portal_acc INTEGER NOT NULL DEFAULT 0,
  portal_linked_at TEXT NULL,
  created_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS series (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  owner_id INTEGER NOT NULL,
  title TEXT NOT NULL,
  tag TEXT NOT NULL DEFAULT '',
  rule_type TEXT NOT NULL,
  p_day INTEGER NULL,
  p_day2 INTEGER NULL,
  p_nth INTEGER NULL,
  p_weekday INTEGER NULL,
  p_count INTEGER NULL,
  shift TEXT NOT NULL DEFAULT 'none',
  bizonly INTEGER NOT NULL DEFAULT 0,
  start_time TEXT NOT NULL DEFAULT '',
  end_time TEXT NOT NULL DEFAULT '',
  todo_auto INTEGER NOT NULL DEFAULT 0,
  p_interval INTEGER NOT NULL DEFAULT 1,
  p_anchor TEXT NULL,
  participants VARCHAR(500) NOT NULL DEFAULT '',
  created_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS events (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  owner_id INTEGER NOT NULL,
  title TEXT NOT NULL,
  kind TEXT NOT NULL,
  tag TEXT NOT NULL DEFAULT '',
  start_date TEXT NOT NULL,
  end_date TEXT NOT NULL,
  start_time TEXT NOT NULL DEFAULT '',
  end_time TEXT NOT NULL DEFAULT '',
  note TEXT NOT NULL DEFAULT '',
  series_id INTEGER NULL,
  ym TEXT NULL,
  detached INTEGER NOT NULL DEFAULT 0,
  family_shared INTEGER NOT NULL DEFAULT 1,
  important INTEGER NOT NULL DEFAULT 0,
  participants VARCHAR(500) NOT NULL DEFAULT '',
  end_before_done TEXT NULL,
  todo_id INTEGER NULL,
  todo_made INTEGER NOT NULL DEFAULT 0,
  created_by INTEGER NOT NULL,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_events_range ON events (start_date, end_date);
CREATE INDEX IF NOT EXISTS ix_events_owner ON events (owner_id);
CREATE INDEX IF NOT EXISTS ix_events_series ON events (series_id, ym);
CREATE TABLE IF NOT EXISTS series_skips (
  series_id INTEGER NOT NULL,
  ym TEXT NOT NULL,
  PRIMARY KEY (series_id, ym)
);
CREATE TABLE IF NOT EXISTS company_holidays (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  hdate TEXT NOT NULL UNIQUE,
  name TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS notification_log (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  ref TEXT NOT NULL UNIQUE,
  sent_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS todos (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  owner_id INTEGER NOT NULL,
  title TEXT NOT NULL,
  kind TEXT NOT NULL DEFAULT 'work',
  tag TEXT NOT NULL DEFAULT '',
  note TEXT NOT NULL DEFAULT '',
  sort_order INTEGER NOT NULL DEFAULT 0,
  family_shared INTEGER NOT NULL DEFAULT 1,
  done_at TEXT NULL,
  doing INTEGER NOT NULL DEFAULT 0,
  due_date TEXT NULL,
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_todos_owner ON todos (owner_id);
CREATE TABLE IF NOT EXISTS app_meta (
  meta_key TEXT NOT NULL PRIMARY KEY,
  meta_value TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS memos (
  owner_id INTEGER NOT NULL PRIMARY KEY,
  body TEXT NOT NULL,
  updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS memo_days (
  owner_id INTEGER NOT NULL,
  day TEXT NOT NULL,
  body TEXT NOT NULL,
  updated_at TEXT NOT NULL,
  PRIMARY KEY (owner_id, day)
);

CREATE TABLE IF NOT EXISTS share_links (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  kind TEXT NOT NULL,
  owner_id INTEGER NOT NULL DEFAULT 0,
  token TEXT NOT NULL UNIQUE,
  created_by INTEGER NOT NULL,
  created_at TEXT NOT NULL,
  UNIQUE (kind, owner_id)
);

-- 家族のアカウントが、その端末でログインしたままにする（v1.123.0）。合言葉はハッシュ（sha256）だけを置く
CREATE TABLE IF NOT EXISTS remember_tokens (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL,
  token_hash TEXT NOT NULL UNIQUE,
  pwv TEXT NOT NULL,
  created_at TEXT NOT NULL,
  last_used_at TEXT NOT NULL,
  expires_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_remember_user ON remember_tokens (user_id);

CREATE TABLE IF NOT EXISTS login_fails (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  email TEXT NOT NULL,
  ip TEXT NOT NULL,
  failed_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_login_fails_email ON login_fails (email, failed_at);
CREATE INDEX IF NOT EXISTS ix_login_fails_ip ON login_fails (ip, failed_at);

CREATE TABLE IF NOT EXISTS event_log (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  event_id INTEGER NOT NULL,
  owner_id INTEGER NOT NULL,
  action TEXT NOT NULL,
  title TEXT NOT NULL,
  date_from TEXT NOT NULL,
  date_to TEXT NOT NULL,
  detail TEXT NOT NULL DEFAULT '',
  changed_at TEXT NOT NULL,
  kind TEXT NOT NULL DEFAULT '',
  start_time TEXT NOT NULL DEFAULT '',
  end_time TEXT NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS ix_event_log_owner ON event_log (owner_id, id);

CREATE TABLE IF NOT EXISTS audit_log (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  at TEXT NOT NULL,
  actor_id INTEGER NULL,
  actor_name TEXT NOT NULL DEFAULT '',
  type TEXT NOT NULL,
  action TEXT NOT NULL,
  label TEXT NOT NULL DEFAULT '',
  target_name TEXT NOT NULL DEFAULT '',
  detail TEXT NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS ix_audit_at ON audit_log (at);
CREATE INDEX IF NOT EXISTS ix_audit_type ON audit_log (type, id);

CREATE TABLE IF NOT EXISTS todo_comments (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  todo_id INTEGER NOT NULL,
  author_id INTEGER NOT NULL,
  body TEXT NOT NULL,
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_todo_comments_todo ON todo_comments (todo_id, id);

CREATE TABLE IF NOT EXISTS todo_comment_files (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  comment_id INTEGER NOT NULL,
  todo_id INTEGER NOT NULL,
  name TEXT NOT NULL DEFAULT '',
  mime TEXT NOT NULL,
  size INTEGER NOT NULL,
  width INTEGER NOT NULL DEFAULT 0,
  height INTEGER NOT NULL DEFAULT 0,
  stored TEXT NOT NULL,
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_tcf_comment ON todo_comment_files (comment_id);
CREATE INDEX IF NOT EXISTS ix_tcf_todo ON todo_comment_files (todo_id);

CREATE TABLE IF NOT EXISTS rooms (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL,
  short TEXT NOT NULL DEFAULT '',
  capacity INTEGER NOT NULL DEFAULT 10,
  equipment TEXT NOT NULL DEFAULT '',
  sort_order INTEGER NOT NULL DEFAULT 0,
  active INTEGER NOT NULL DEFAULT 1
);

CREATE TABLE IF NOT EXISTS room_bookings (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  room_id INTEGER NOT NULL,
  bdate TEXT NOT NULL,
  start_time TEXT NOT NULL,
  end_time TEXT NOT NULL,
  title TEXT NOT NULL,
  kind TEXT NOT NULL DEFAULT 'meeting',
  pax INTEGER NOT NULL DEFAULT 1,
  owner_id INTEGER NOT NULL,
  is_private INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL,
  updated_by INTEGER NULL,
  participants TEXT NOT NULL DEFAULT '',
  notify_pre INTEGER NOT NULL DEFAULT 1
);
CREATE INDEX IF NOT EXISTS ix_room_bookings_day ON room_bookings (bdate, room_id);

CREATE TABLE IF NOT EXISTS inspection_items (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  plan TEXT NOT NULL DEFAULT 'Pマーク',
  title TEXT NOT NULL,
  months TEXT NOT NULL DEFAULT '',
  due_rule TEXT NOT NULL DEFAULT 'last',
  alert_days INTEGER NOT NULL DEFAULT 7,
  alert_due INTEGER NOT NULL DEFAULT 1,
  alert_late INTEGER NOT NULL DEFAULT 1,
  alert_check INTEGER NOT NULL DEFAULT 1,
  owner_id INTEGER NOT NULL,
  checker_id INTEGER NULL,
  steps TEXT NOT NULL DEFAULT '',
  need_attach INTEGER NOT NULL DEFAULT 0,
  active INTEGER NOT NULL DEFAULT 1,
  sort_order INTEGER NOT NULL DEFAULT 0,
  created_by INTEGER NULL,
  doc_id INTEGER NULL,
  doc_page INTEGER NULL,
  created_at TEXT NOT NULL
);

-- 年間計画の元の資料（PDF から取り込んだときに残す。ファイルは data/inspect_docs/。年度ごと）
CREATE TABLE IF NOT EXISTS inspection_docs (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  fy INTEGER NOT NULL,
  name TEXT NOT NULL DEFAULT '',
  size INTEGER NOT NULL DEFAULT 0,
  pages INTEGER NOT NULL DEFAULT 0,
  items INTEGER NOT NULL DEFAULT 0,
  stored TEXT NOT NULL,
  created_by INTEGER NULL,
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_inspection_docs_fy ON inspection_docs (fy);

CREATE TABLE IF NOT EXISTS inspection_runs (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  item_id INTEGER NOT NULL,
  ym TEXT NOT NULL,
  due_date TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'open',
  todo_id INTEGER NULL,
  done_at TEXT NULL,
  done_by INTEGER NULL,
  checked_at TEXT NULL,
  checked_by INTEGER NULL,
  note TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS ux_inspection_runs ON inspection_runs (item_id, ym);
CREATE INDEX IF NOT EXISTS ix_inspection_runs_todo ON inspection_runs (todo_id);
