-- Lineage for the two tables of 20261220150000, so the assistant can cite where they come from.
-- The canonical graph is regenerated whole by ingestion/build_kb_lineage.py; this is only its delta.
WITH t (name, slug, loader, doc) AS (VALUES
  ('liph_plan', 'liph-2026-2028', 'db/load-liph.mjs', 'docs/LIPH_ANALYTICS_READABILITY.md'),
  ('liph_item_count', 'liph-2026-2028', 'db/load-liph.mjs', 'docs/LIPH_ANALYTICS_READABILITY.md')
), n (key, kind) AS (
  SELECT 'table:' || name, 'table' FROM t
  UNION SELECT 'dataset:' || slug, 'dataset' FROM t
  UNION SELECT 'script:' || loader, 'ingestion_script' FROM t
  UNION SELECT 'doc:' || doc, 'document' FROM t
  UNION SELECT 'migration:20261220150000_liph.sql', 'migration'
)
INSERT INTO public.kb_node (key, kind, label, origin, source_kind, source_ref, status)
SELECT key, kind, substr(key, strpos(key, ':') + 1), 'asserted', 'migration', 'supabase/migrations/20261220150000_liph.sql', 'approved'
FROM n ON CONFLICT (key) DO NOTHING;

WITH t (name, slug, loader, doc) AS (VALUES
  ('liph_plan', 'liph-2026-2028', 'db/load-liph.mjs', 'docs/LIPH_ANALYTICS_READABILITY.md'),
  ('liph_item_count', 'liph-2026-2028', 'db/load-liph.mjs', 'docs/LIPH_ANALYTICS_READABILITY.md')
), e (src, relation, dst, note) AS (
  SELECT 'table:' || name, 'built-by', 'migration:20261220150000_liph.sql', 'create table' FROM t
  UNION ALL SELECT 'table:' || name, 'built-by', 'script:' || loader, 'writes' FROM t
  UNION ALL SELECT 'table:' || name, 'derived-from', 'dataset:' || slug, 'registered source dataset' FROM t
  UNION ALL SELECT 'table:' || name, 'reconciled-in', 'doc:' || doc, NULL FROM t
)
INSERT INTO public.kb_edge (src_node_id, relation, dst_node_id, origin, source_kind, source_ref, note, status)
SELECT s.node_id, e.relation, d.node_id, 'asserted', 'migration', 'supabase/migrations/20261220150000_liph.sql', e.note, 'approved'
FROM e JOIN public.kb_node s ON s.key = e.src JOIN public.kb_node d ON d.key = e.dst
ON CONFLICT (src_node_id, relation, dst_node_id) DO NOTHING;
