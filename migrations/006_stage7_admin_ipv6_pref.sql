-- Stage 7: per-admin "show IPv6" preference.
-- Controls whether the subnet list/search/usage on the main page includes v6
-- rows for this admin. Defaults to 1 (on) so existing admins keep current
-- behavior; each admin toggles their own state from the top of /subnets.
ALTER TABLE admins ADD COLUMN show_ipv6 INTEGER NOT NULL DEFAULT 1
    CHECK (show_ipv6 IN (0, 1));
