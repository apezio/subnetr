-- Stage 10: per-admin "show PTR" preference.
-- Controls whether the per-IP table on a subnet page shows a reverse-DNS (PTR)
-- column, fetched live from PowerDNS. Defaults to 0 (off) so existing admins
-- incur no DNS lookups until they opt in; each admin toggles their own state
-- from the IP list header on a subnet page.
ALTER TABLE admins ADD COLUMN show_ptr INTEGER NOT NULL DEFAULT 0
    CHECK (show_ptr IN (0, 1));
