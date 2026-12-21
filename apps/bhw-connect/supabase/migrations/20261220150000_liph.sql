-- The Local Investment Plan for Health on the card standard (docs/CARD_STANDARD.md). Tables, one summary,
-- access and registry rows only. Counts are loaded by the server operator (db/load-liph.mjs), never in a
-- migration. Field rules: docs/LIPH_ANALYTICS_READABILITY.md. There is no peso column on purpose: the
-- costs in the source contain entry errors that make every total meaningless.

-- One row per plan in the source, with or without items.
CREATE TABLE public.liph_plan (
  id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  dataset_id bigint NOT NULL REFERENCES public.dim_dataset(dataset_id),
  source_code text NOT NULL,
  plan_name text NOT NULL CHECK (length(trim(plan_name)) > 0),
  geo_code text NOT NULL REFERENCES public.dim_geo(geo_code),
  node_code text REFERENCES public.dim_geo(geo_code),
  region_code text NOT NULL REFERENCES public.dim_geo(geo_code),
  province_code text REFERENCES public.dim_geo(geo_code),
  UNIQUE (dataset_id, source_code),
  UNIQUE (dataset_id, geo_code)
);
COMMENT ON TABLE public.liph_plan IS 'A three-year Local Investment Plan for Health of one province or independent city. A plan without rows in liph_item_count has no items in the source, which is not the same as having no plan.';

CREATE TABLE public.liph_item_count (
  id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  plan_id bigint NOT NULL REFERENCES public.liph_plan(id),
  plan_year smallint NOT NULL CHECK (plan_year BETWEEN 2020 AND 2100),
  breakdown text NOT NULL CHECK (breakdown IN ('all','payer','program','expense')),
  category_no smallint NOT NULL CHECK (category_no >= 0),
  label text NOT NULL CHECK (length(trim(label)) > 0),
  n_items integer NOT NULL CHECK (n_items > 0),
  UNIQUE (plan_id, plan_year, breakdown, category_no),
  CHECK ((breakdown = 'all') = (category_no = 0))
);
COMMENT ON TABLE public.liph_item_count IS 'Planned items per plan and year. Each breakdown counts the same items again, so breakdowns are never added together. An item is one thing to be funded in one year, whatever its cost.';

-- The same counts for the country and each region.
CREATE VIEW public.liph_area_summary WITH (security_invoker = true) AS
SELECT p.dataset_id,
  CASE WHEN grouping(p.region_code) = 0 THEN p.region_code ELSE 'PH' END AS scope_code,
  c.plan_year, c.breakdown, c.category_no, c.label,
  sum(c.n_items)::int AS n_items, count(*)::int AS n_plans
FROM public.liph_item_count c
JOIN public.liph_plan p ON p.id = c.plan_id
GROUP BY GROUPING SETS (
  (p.dataset_id, c.plan_year, c.breakdown, c.category_no, c.label),
  (p.dataset_id, c.plan_year, c.breakdown, c.category_no, c.label, p.region_code)
);

ALTER TABLE public.liph_plan ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.liph_item_count ENABLE ROW LEVEL SECURITY;
CREATE POLICY liph_plan_public_read ON public.liph_plan FOR SELECT TO anon, authenticated USING (true);
CREATE POLICY liph_item_count_public_read ON public.liph_item_count FOR SELECT TO anon, authenticated USING (true);
-- Override inherited blanket grants (including TRUNCATE, which row security does not cover).
REVOKE ALL ON public.liph_plan, public.liph_item_count, public.liph_area_summary FROM anon, authenticated;
REVOKE ALL ON SEQUENCE public.liph_plan_id_seq, public.liph_item_count_id_seq FROM anon, authenticated;
GRANT SELECT ON public.liph_plan, public.liph_item_count, public.liph_area_summary TO anon, authenticated;

-- Registry: what the assistant may query, and what it must say about it.
INSERT INTO public.dataset_registry (table_name, title, summary, grain, dataset_slug, exposure, source_kind, status, notes_md, doc_path) VALUES
  ('liph_plan', 'Local Investment Plans for Health',
   'Each province or independent city with a 2026 to 2028 health investment plan record in LIPHIS.', 'One plan per province or independent city.',
   'liph-2026-2028', 'public', 'hand_written', 'approved',
   'A plan with no rows in liph_item_count has no items in the source: never say that the place has no plan or invests nothing. Municipalities and component cities plan inside their province''s plan.',
   'docs/LIPH_ANALYTICS_READABILITY.md'),
  ('liph_item_count', 'Planned health items by payer, program and expense type',
   'How many items each plan lists for each year, in all and by who is expected to pay, program and expense type.', 'One category of one breakdown per plan and year.',
   'liph-2026-2028', 'public', 'hand_written', 'approved',
   'Counts of items, never pesos: no amount is available, because costs in the source contain entry errors. Always filter on one breakdown; breakdowns repeat the same items and must not be added together. More items does not mean more money or a better plan, so never rank places. These are plans, not spending.',
   'docs/LIPH_ANALYTICS_READABILITY.md')
ON CONFLICT (table_name) DO NOTHING;

INSERT INTO public.dataset_column (registry_id, column_name, ordinal, data_type, allowed_values, meaning, unit, role, is_join_key, joins_to, is_queryable, status)
SELECT r.registry_id, c.column_name, c.ordinal, c.data_type, string_to_array(c.allowed_values, '|'), c.meaning, NULL, c.role, c.joins_to IS NOT NULL, c.joins_to, c.is_queryable, 'approved'
FROM (VALUES
  ('liph_plan','id',1,'bigint',NULL,'Row identifier used by liph_item_count.','key',NULL,true),
  ('liph_plan','dataset_id',2,'bigint',NULL,'The release this row belongs to.','key','dim_dataset.dataset_id',true),
  ('liph_plan','source_code',3,'text',NULL,'The source system''s own code.','meta',NULL,false),
  ('liph_plan','plan_name',4,'text',NULL,'Province or city that owns the plan.','dimension',NULL,true),
  ('liph_plan','geo_code',5,'text',NULL,'The place.','key','dim_geo.geo_code',true),
  ('liph_plan','node_code',6,'text',NULL,'Province-level area that is the same city.','key','dim_geo.geo_code',true),
  ('liph_plan','region_code',7,'text',NULL,'Region of the place.','key','dim_geo.geo_code',true),
  ('liph_plan','province_code',8,'text',NULL,'Province-level area that contains a city.','key','dim_geo.geo_code',true),
  ('liph_item_count','id',1,'bigint',NULL,'Row identifier.','meta',NULL,false),
  ('liph_item_count','plan_id',2,'bigint',NULL,'The plan.','key','liph_plan.id',true),
  ('liph_item_count','plan_year',3,'smallint',NULL,'Year the items are planned for.','dimension',NULL,true),
  ('liph_item_count','breakdown',4,'text','all|payer|program|expense','How the items are grouped. all is the total.','dimension',NULL,true),
  ('liph_item_count','category_no',5,'smallint',NULL,'Order of the category in its breakdown.','meta',NULL,false),
  ('liph_item_count','label',6,'text',NULL,'The category. No funding source yet means that the item is unfunded.','dimension',NULL,true),
  ('liph_item_count','n_items',7,'integer',NULL,'Number of planned items.','measure',NULL,true)
) AS c (table_name, column_name, ordinal, data_type, allowed_values, meaning, role, joins_to, is_queryable)
JOIN public.dataset_registry r ON r.table_name = c.table_name
ON CONFLICT (registry_id, column_name) DO NOTHING;
