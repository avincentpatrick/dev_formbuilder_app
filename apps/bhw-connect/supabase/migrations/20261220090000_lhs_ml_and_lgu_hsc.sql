-- Two datasets on the card standard (docs/CARD_STANDARD.md): Local Health Systems Maturity Levels and
-- the LGU Health Scorecard. Tables, summaries, access and registry rows only. Results are loaded by the
-- server operator (db/load-lhs-ml.mjs, db/load-lgu-hsc.mjs), never in a migration.
-- Field rules: docs/LHS_ML_ANALYTICS_READABILITY.md and docs/LGU_HSC_ANALYTICS_READABILITY.md.

-- One row per registered UHC integration site, with or without a form for the year.
CREATE TABLE public.lhsml_system (
  id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  dataset_id bigint NOT NULL REFERENCES public.dim_dataset(dataset_id),
  source_code text NOT NULL,
  fiscal_year smallint NOT NULL CHECK (fiscal_year BETWEEN 2021 AND 2100),
  system_name text NOT NULL CHECK (length(trim(system_name)) > 0),
  system_type text NOT NULL CHECK (system_type IN ('province','city')),
  geo_code text REFERENCES public.dim_geo(geo_code),
  node_code text REFERENCES public.dim_geo(geo_code),
  region_code text NOT NULL REFERENCES public.dim_geo(geo_code),
  province_code text REFERENCES public.dim_geo(geo_code),
  form_status text NOT NULL CHECK (form_status IN ('level','not_stated','no_form')),
  maturity_level text CHECK (maturity_level IN ('functional','organizational','preparatory','ongoing')),
  boundary_note text,
  UNIQUE (dataset_id, source_code, fiscal_year),
  UNIQUE (dataset_id, geo_code, fiscal_year),
  CHECK ((form_status = 'level') = (maturity_level IS NOT NULL)),
  CHECK (geo_code IS NOT NULL OR boundary_note IS NOT NULL)
);
COMMENT ON TABLE public.lhsml_system IS 'LHS ML result per UHC integration site and year. The level is the source''s own. no_form is not the lowest level; not_stated is never recomputed.';
COMMENT ON COLUMN public.lhsml_system.node_code IS 'For a city that is also its own province-level area in dim_geo, that area''s code.';

CREATE TABLE public.lhsml_characteristic (
  id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  system_id bigint NOT NULL REFERENCES public.lhsml_system(id),
  characteristic_no smallint NOT NULL CHECK (characteristic_no BETWEEN 1 AND 10),
  preparatory boolean NOT NULL,
  organizational boolean NOT NULL,
  functional boolean NOT NULL,
  UNIQUE (system_id, characteristic_no)
);
COMMENT ON TABLE public.lhsml_characteristic IS 'The three steps of each of the ten characteristics. Steps are independent flags: a later one can be achieved without an earlier one.';

-- How many systems achieved each step of each characteristic, for the country and each region.
CREATE VIEW public.lhsml_characteristic_summary WITH (security_invoker = true) AS
SELECT s.dataset_id, s.fiscal_year,
  CASE WHEN grouping(s.region_code) = 0 THEN s.region_code ELSE 'PH' END AS scope_code,
  c.characteristic_no, count(*)::int AS n_systems,
  count(*) FILTER (WHERE c.preparatory)::int AS n_preparatory,
  count(*) FILTER (WHERE c.organizational)::int AS n_organizational,
  count(*) FILTER (WHERE c.functional)::int AS n_functional
FROM public.lhsml_characteristic c
JOIN public.lhsml_system s ON s.id = c.system_id
GROUP BY GROUPING SETS (
  (s.dataset_id, s.fiscal_year, c.characteristic_no),
  (s.dataset_id, s.fiscal_year, c.characteristic_no, s.region_code)
);

CREATE TABLE public.hsc_indicator (
  id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  dataset_id bigint NOT NULL REFERENCES public.dim_dataset(dataset_id),
  indicator_no integer NOT NULL,
  sort_order smallint NOT NULL,
  label text NOT NULL CHECK (length(trim(label)) > 0),
  source_title text NOT NULL,
  category text NOT NULL,
  unit text NOT NULL CHECK (unit IN ('percent','yes_no','count','per_100k')),
  target_value double precision CHECK (target_value > 0 AND target_value <= 100),
  value_only_reason text,
  lgu_types text[] NOT NULL CHECK (lgu_types <@ ARRAY['province','city','municipality'] AND cardinality(lgu_types) > 0),
  supplied_by text NOT NULL,
  UNIQUE (dataset_id, indicator_no),
  CHECK ((target_value IS NULL) = (value_only_reason IS NOT NULL))
);
COMMENT ON TABLE public.hsc_indicator IS 'LGU HSC indicator as defined for one year. target_value is null when the source states no usable target; that indicator gets no verdict.';

CREATE TABLE public.hsc_lgu (
  id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  dataset_id bigint NOT NULL REFERENCES public.dim_dataset(dataset_id),
  source_code text NOT NULL,
  lgu_type text NOT NULL CHECK (lgu_type IN ('province','city','municipality')),
  geo_code text NOT NULL REFERENCES public.dim_geo(geo_code),
  node_code text REFERENCES public.dim_geo(geo_code),
  region_code text NOT NULL REFERENCES public.dim_geo(geo_code),
  province_code text REFERENCES public.dim_geo(geo_code),
  UNIQUE (dataset_id, geo_code),
  UNIQUE (dataset_id, source_code)
);
COMMENT ON TABLE public.hsc_lgu IS 'LGUs with a scorecard for the year. city = highly urbanized or independent component city; municipality includes component cities.';

CREATE TABLE public.hsc_result (
  id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  lgu_id bigint NOT NULL REFERENCES public.hsc_lgu(id),
  indicator_id bigint NOT NULL REFERENCES public.hsc_indicator(id),
  result_status text NOT NULL CHECK (result_status IN ('reported','not_reported','not_applicable')),
  result_value double precision,
  UNIQUE (lgu_id, indicator_id),
  CHECK ((result_status = 'reported') = (result_value IS NOT NULL)),
  CHECK (result_value IS NULL OR (result_value >= 0 AND result_value < 'Infinity'::double precision))
);
COMMENT ON TABLE public.hsc_result IS 'Source values, never capped: a percentage over 100 is kept and shown with a warning. not_reported is never zero.';
CREATE INDEX hsc_result_indicator_idx ON public.hsc_result (indicator_id);

-- "Met N of M" for one LGU. M counts reported indicators with a target; this is a count, not a score.
CREATE VIEW public.hsc_lgu_summary WITH (security_invoker = true) AS
SELECT l.dataset_id, l.id AS lgu_id, l.geo_code, l.node_code, g.geo_name, l.lgu_type, l.region_code, l.province_code,
  count(*) FILTER (WHERE i.target_value IS NOT NULL AND r.result_status = 'reported' AND r.result_value >= i.target_value)::int AS n_met,
  count(*) FILTER (WHERE i.target_value IS NOT NULL AND r.result_status = 'reported')::int AS n_rated,
  count(*) FILTER (WHERE i.target_value IS NOT NULL AND r.result_status = 'not_reported')::int AS n_not_reported,
  count(*) FILTER (WHERE i.target_value IS NOT NULL AND r.result_status = 'not_applicable')::int AS n_not_applicable
FROM public.hsc_lgu l
JOIN public.dim_geo g ON g.geo_code = l.geo_code
JOIN public.hsc_result r ON r.lgu_id = l.id
JOIN public.hsc_indicator i ON i.id = r.indicator_id
GROUP BY l.id, g.geo_name;

-- How many LGUs of one type met each target: for the country, a region, or a province's municipalities.
CREATE VIEW public.hsc_indicator_summary WITH (security_invoker = true) AS
SELECT l.dataset_id, i.indicator_no, l.lgu_type,
  CASE WHEN grouping(l.province_code) = 0 THEN l.province_code
       WHEN grouping(l.region_code) = 0 THEN l.region_code ELSE 'PH' END AS scope_code,
  count(*)::int AS n_lgus,
  count(*) FILTER (WHERE r.result_status = 'reported')::int AS n_reported,
  count(*) FILTER (WHERE r.result_status = 'not_reported')::int AS n_not_reported,
  count(*) FILTER (WHERE r.result_status = 'not_applicable')::int AS n_not_applicable,
  CASE WHEN i.target_value IS NULL THEN NULL
    ELSE count(*) FILTER (WHERE r.result_status = 'reported' AND r.result_value >= i.target_value)::int END AS n_met
FROM public.hsc_result r
JOIN public.hsc_lgu l ON l.id = r.lgu_id
JOIN public.hsc_indicator i ON i.id = r.indicator_id
GROUP BY GROUPING SETS (
  (l.dataset_id, i.indicator_no, i.target_value, l.lgu_type),
  (l.dataset_id, i.indicator_no, i.target_value, l.lgu_type, l.region_code),
  (l.dataset_id, i.indicator_no, i.target_value, l.lgu_type, l.region_code, l.province_code)
)
HAVING grouping(l.province_code) = 1 OR (l.lgu_type = 'municipality' AND l.province_code IS NOT NULL);

ALTER TABLE public.lhsml_system ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.lhsml_characteristic ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.hsc_indicator ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.hsc_lgu ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.hsc_result ENABLE ROW LEVEL SECURITY;
CREATE POLICY lhsml_system_public_read ON public.lhsml_system FOR SELECT TO anon, authenticated USING (true);
CREATE POLICY lhsml_characteristic_public_read ON public.lhsml_characteristic FOR SELECT TO anon, authenticated USING (true);
CREATE POLICY hsc_indicator_public_read ON public.hsc_indicator FOR SELECT TO anon, authenticated USING (true);
CREATE POLICY hsc_lgu_public_read ON public.hsc_lgu FOR SELECT TO anon, authenticated USING (true);
CREATE POLICY hsc_result_public_read ON public.hsc_result FOR SELECT TO anon, authenticated USING (true);
-- Override inherited blanket grants (including TRUNCATE, which row security does not cover).
REVOKE ALL ON public.lhsml_system, public.lhsml_characteristic, public.lhsml_characteristic_summary, public.hsc_indicator,
  public.hsc_lgu, public.hsc_result, public.hsc_lgu_summary, public.hsc_indicator_summary FROM anon, authenticated;
REVOKE ALL ON SEQUENCE public.lhsml_system_id_seq, public.lhsml_characteristic_id_seq, public.hsc_indicator_id_seq,
  public.hsc_lgu_id_seq, public.hsc_result_id_seq FROM anon, authenticated;
GRANT SELECT ON public.lhsml_system, public.lhsml_characteristic, public.lhsml_characteristic_summary, public.hsc_indicator,
  public.hsc_lgu, public.hsc_result, public.hsc_lgu_summary, public.hsc_indicator_summary TO anon, authenticated;

-- Registry: what the assistant may query, and what it must say about it.
INSERT INTO public.dataset_registry (table_name, title, summary, grain, dataset_slug, exposure, source_kind, status, notes_md, doc_path) VALUES
  ('lhsml_system', 'Local health system maturity level by province and independent city',
   'The LHS ML result for each registered UHC integration site in one fiscal year.', 'One integration site per fiscal year.',
   'lhs-ml-2025', 'public', 'hand_written', 'approved',
   'The weakest of ten characteristics decides the level. no_form means no form was recorded for the year, never the lowest level. not_stated means the source gives no level and none is inferred. There is no regional or national level: count systems, never average. Municipalities and barangays inherit no level.',
   'docs/LHS_ML_ANALYTICS_READABILITY.md'),
  ('lhsml_characteristic', 'Ten characteristics of local health system maturity',
   'Whether each site achieved the preparatory, organizational and functional step of each characteristic.', 'One characteristic per site and year.',
   'lhs-ml-2025', 'public', 'hand_written', 'approved',
   'Steps are independent: never reduce them to a highest step. Characteristics: 1 unified governance, 2 strategic and investment planning, 3 financial management, 4 human resources for health, 5 information system, 6 epidemiology and surveillance, 7 procurement and supply chain, 8 referral system, 9 disaster risk reduction and management in health, 10 health promotion.',
   'docs/LHS_ML_ANALYTICS_READABILITY.md'),
  ('hsc_indicator', 'LGU Health Scorecard indicators', 'Definition, unit, target and LGU types of each scorecard indicator for one year.', 'One indicator per year.',
   'lgu-hsc-2024', 'public', 'hand_written', 'approved',
   'A null target means no verdict is possible; value_only_reason says why. The source supplies no rating bands.', 'docs/LGU_HSC_ANALYTICS_READABILITY.md'),
  ('hsc_lgu', 'LGUs with a health scorecard', 'Each LGU with a scorecard for the year, its type and its place.', 'One LGU per year.',
   'lgu-hsc-2024', 'public', 'hand_written', 'approved',
   'Compare LGUs of the same lgu_type only. municipality includes component cities.', 'docs/LGU_HSC_ANALYTICS_READABILITY.md'),
  ('hsc_result', 'LGU Health Scorecard results', 'The value each LGU reported for each indicator that applies to it.', 'One indicator per LGU.',
   'lgu-hsc-2024', 'public', 'hand_written', 'approved',
   'Yes/no indicators hold 100 and 0: say yes and no, never a percentage. Values over 100 percent come from estimated denominators or entry errors and are kept as reported. not_reported is never zero or failed. Never average LGU values or rank LGUs.',
   'docs/LGU_HSC_ANALYTICS_READABILITY.md')
ON CONFLICT (table_name) DO NOTHING;

INSERT INTO public.dataset_column (registry_id, column_name, ordinal, data_type, allowed_values, meaning, unit, role, is_join_key, joins_to, is_queryable, status)
SELECT r.registry_id, c.column_name, c.ordinal, c.data_type, string_to_array(c.allowed_values, '|'), c.meaning, NULL, c.role, c.joins_to IS NOT NULL, c.joins_to, c.is_queryable, 'approved'
FROM (VALUES
  ('lhsml_system','id',1,'bigint',NULL,'Row identifier used by lhsml_characteristic.','key',NULL,true),
  ('lhsml_system','dataset_id',2,'bigint',NULL,'The release this row belongs to.','key','dim_dataset.dataset_id',true),
  ('lhsml_system','source_code',3,'text',NULL,'The source system''s own code.','meta',NULL,false),
  ('lhsml_system','fiscal_year',4,'smallint',NULL,'Year monitored.','dimension',NULL,true),
  ('lhsml_system','system_name',5,'text',NULL,'Province or city name.','dimension',NULL,true),
  ('lhsml_system','system_type',6,'text','province|city','city is a highly urbanized or independent component city.','dimension',NULL,true),
  ('lhsml_system','geo_code',7,'text',NULL,'The place. Null when the source record covers an area that has since been divided.','key','dim_geo.geo_code',true),
  ('lhsml_system','node_code',8,'text',NULL,'Province-level area that is the same city.','key','dim_geo.geo_code',true),
  ('lhsml_system','region_code',9,'text',NULL,'Region of the place.','key','dim_geo.geo_code',true),
  ('lhsml_system','province_code',10,'text',NULL,'Province-level area that contains a city.','key','dim_geo.geo_code',true),
  ('lhsml_system','form_status',11,'text','level|not_stated|no_form','Whether the source gives a level for the year.','dimension',NULL,true),
  ('lhsml_system','maturity_level',12,'text','functional|organizational|preparatory|ongoing','The source''s result. ongoing means the preparatory level is not yet completed.','dimension',NULL,true),
  ('lhsml_system','boundary_note',13,'text',NULL,'Why a record has no current place.','dimension',NULL,true),
  ('lhsml_characteristic','id',1,'bigint',NULL,'Row identifier.','meta',NULL,false),
  ('lhsml_characteristic','system_id',2,'bigint',NULL,'The integration site and year.','key','lhsml_system.id',true),
  ('lhsml_characteristic','characteristic_no',3,'smallint',NULL,'1 to 10, in source order.','dimension',NULL,true),
  ('lhsml_characteristic','preparatory',4,'boolean',NULL,'Preparatory step achieved.','dimension',NULL,true),
  ('lhsml_characteristic','organizational',5,'boolean',NULL,'Organizational step achieved.','dimension',NULL,true),
  ('lhsml_characteristic','functional',6,'boolean',NULL,'Functional step achieved.','dimension',NULL,true),
  ('hsc_indicator','id',1,'bigint',NULL,'Row identifier used by hsc_result.','key',NULL,true),
  ('hsc_indicator','dataset_id',2,'bigint',NULL,'The release this row belongs to.','key','dim_dataset.dataset_id',true),
  ('hsc_indicator','indicator_no',3,'integer',NULL,'The source''s number for this indicator in this year.','dimension',NULL,true),
  ('hsc_indicator','sort_order',4,'smallint',NULL,'Display order.','meta',NULL,false),
  ('hsc_indicator','label',5,'text',NULL,'Short name for readers.','dimension',NULL,true),
  ('hsc_indicator','source_title',6,'text',NULL,'Full title in the source.','dimension',NULL,true),
  ('hsc_indicator','category',7,'text',NULL,'The scorecard''s own grouping.','dimension',NULL,true),
  ('hsc_indicator','unit',8,'text','percent|yes_no|count|per_100k','Unit of the result.','dimension',NULL,true),
  ('hsc_indicator','target_value',9,'double precision',NULL,'National target. Null when the source states no usable one.','measure',NULL,true),
  ('hsc_indicator','value_only_reason',10,'text',NULL,'Why no verdict is given.','dimension',NULL,true),
  ('hsc_indicator','lgu_types',11,'text[]',NULL,'LGU types the indicator applies to.','dimension',NULL,true),
  ('hsc_indicator','supplied_by',12,'text',NULL,'Who supplies the value.','dimension',NULL,true),
  ('hsc_lgu','id',1,'bigint',NULL,'Row identifier used by hsc_result.','key',NULL,true),
  ('hsc_lgu','dataset_id',2,'bigint',NULL,'The release this row belongs to.','key','dim_dataset.dataset_id',true),
  ('hsc_lgu','source_code',3,'text',NULL,'The source system''s own code.','meta',NULL,false),
  ('hsc_lgu','lgu_type',4,'text','province|city|municipality','city is highly urbanized or independent; municipality includes component cities.','dimension',NULL,true),
  ('hsc_lgu','geo_code',5,'text',NULL,'The place.','key','dim_geo.geo_code',true),
  ('hsc_lgu','node_code',6,'text',NULL,'Province-level area that is the same city.','key','dim_geo.geo_code',true),
  ('hsc_lgu','region_code',7,'text',NULL,'Region of the place.','key','dim_geo.geo_code',true),
  ('hsc_lgu','province_code',8,'text',NULL,'Province-level area that contains it.','key','dim_geo.geo_code',true),
  ('hsc_result','id',1,'bigint',NULL,'Row identifier.','meta',NULL,false),
  ('hsc_result','lgu_id',2,'bigint',NULL,'The LGU.','key','hsc_lgu.id',true),
  ('hsc_result','indicator_id',3,'bigint',NULL,'The indicator.','key','hsc_indicator.id',true),
  ('hsc_result','result_status',4,'text','reported|not_reported|not_applicable','Whether there is a value.','dimension',NULL,true),
  ('hsc_result','result_value',5,'double precision',NULL,'The value in the indicator''s unit.','measure',NULL,true)
) AS c (table_name, column_name, ordinal, data_type, allowed_values, meaning, role, joins_to, is_queryable)
JOIN public.dataset_registry r ON r.table_name = c.table_name
ON CONFLICT (registry_id, column_name) DO NOTHING;
