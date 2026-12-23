-- Made-up results for the card-standard datasets: local development and CI only, never the server.
-- Places are real geography from dim_geo; every result below is generated from a hash of the place code
-- and describes nothing. Safe to run twice, and it never adds to a table that already holds rows.
INSERT INTO public.dim_dataset (slug, name, source_name, methodology_md, geo_join_level, as_of_date, version, status)
SELECT v.* FROM (VALUES
  ('lhs-ml-2025', 'Local Health Systems Maturity Levels, fiscal year 2025', 'MADE-UP DEVELOPMENT DATA in the shape of the DOH LHSMLIS', 'Generated. Describes no real place.', 'province'::public.geo_level_enum, DATE '2026-11-04', 'dev', 'published'),
  ('lgu-hsc-2024', 'LGU Health Scorecard, 2024', 'MADE-UP DEVELOPMENT DATA in the shape of the DOH LGU Health Scorecard', 'Generated. Describes no real place.', 'citymun'::public.geo_level_enum, DATE '2026-11-03', 'dev', 'published'),
  ('liph-2026-2028', 'Local Investment Plans for Health, 2026 to 2028', 'MADE-UP DEVELOPMENT DATA in the shape of the DOH LIPHIS', 'Generated. Describes no real place.', 'province'::public.geo_level_enum, DATE '2026-10-29', 'dev', 'published')
) AS v(slug, name, source_name, methodology_md, geo_join_level, as_of_date, version, status)
WHERE NOT EXISTS (SELECT 1 FROM public.dim_dataset d WHERE d.slug = v.slug);

CREATE TEMP TABLE seed_place AS
WITH single AS (
  SELECT parent_code AS node, min(geo_code) AS city FROM public.dim_geo
  WHERE geo_level = 'citymun' AND parent_code <> '13817' GROUP BY parent_code HAVING count(*) = 1
)
SELECT g.geo_code, g.geo_name, s.node AS node_code, g.region_code,
  CASE WHEN g.geo_level = 'citymun' THEN g.parent_code END AS province_code,
  CASE WHEN s.node IS NOT NULL OR g.geo_code IN ('13806', '0105518', '1908703') THEN 'city'
       WHEN g.geo_level = 'province' THEN 'province' ELSE 'municipality' END AS lgu_type
FROM public.dim_geo g LEFT JOIN single s ON s.city = g.geo_code
WHERE (g.geo_level = 'citymun' AND g.parent_code <> '13806')
   OR (g.geo_level = 'province' AND g.geo_code NOT IN (SELECT node FROM single) AND g.geo_code NOT IN ('13817', '19999'));

-- A whole number from 0 to 99, always the same for the same words.
CREATE FUNCTION pg_temp.pick(seed text) RETURNS int LANGUAGE sql IMMUTABLE AS
$$ SELECT (('x' || substr(md5(seed), 1, 7))::bit(28)::int) % 100 $$;

INSERT INTO public.lhsml_system (dataset_id, source_code, fiscal_year, system_name, system_type, geo_code, node_code, region_code, province_code, form_status, maturity_level)
SELECT d.dataset_id, p.geo_code, 2025, trim(p.geo_name), p.lgu_type, p.geo_code, p.node_code, p.region_code, p.province_code,
  CASE WHEN p.k >= 90 THEN 'no_form' WHEN p.k >= 86 THEN 'not_stated' ELSE 'level' END,
  CASE WHEN p.k >= 86 THEN NULL WHEN p.k < 12 THEN 'functional' WHEN p.k < 40 THEN 'organizational' WHEN p.k < 70 THEN 'preparatory' ELSE 'ongoing' END
FROM (SELECT *, pg_temp.pick('lhs' || geo_code) AS k FROM seed_place WHERE lgu_type <> 'municipality' AND geo_code NOT IN ('19087', '19088')) p
CROSS JOIN public.dim_dataset d
WHERE d.slug = 'lhs-ml-2025' AND NOT EXISTS (SELECT 1 FROM public.lhsml_system);
INSERT INTO public.lhsml_system (dataset_id, source_code, fiscal_year, system_name, system_type, region_code, form_status, maturity_level, boundary_note)
SELECT dataset_id, 'undivided', 2025, 'MAGUINDANAO', 'province', '19', 'level', 'preparatory',
  'The source has one record for Maguindanao from before it was divided into two provinces.'
FROM public.dim_dataset WHERE slug = 'lhs-ml-2025' AND NOT EXISTS (SELECT 1 FROM public.lhsml_system WHERE geo_code IS NULL);

INSERT INTO public.lhsml_characteristic (system_id, characteristic_no, preparatory, organizational, functional)
SELECT s.id, n,
  s.maturity_level IS DISTINCT FROM 'ongoing' OR (n <> 5 AND pg_temp.pick(s.source_code || n || 'p') < 80),
  CASE WHEN s.form_status = 'not_stated' THEN n <> 5
       WHEN s.maturity_level IN ('functional', 'organizational') THEN true
       ELSE n <> 3 AND n <> 5 AND pg_temp.pick(s.source_code || n || 'o') < 45 END,
  CASE WHEN s.form_status = 'not_stated' OR s.maturity_level = 'functional' THEN true
       ELSE n <> 3 AND n <> 5 AND pg_temp.pick(s.source_code || n || 'f') < 20 END
FROM public.lhsml_system s CROSS JOIN generate_series(1, 10) n
WHERE s.form_status <> 'no_form' AND NOT EXISTS (SELECT 1 FROM public.lhsml_characteristic);

INSERT INTO public.hsc_indicator (dataset_id, indicator_no, sort_order, label, source_title, category, unit, target_value, value_only_reason, lgu_types, supplied_by)
SELECT d.dataset_id, v.no, row_number() OVER (ORDER BY v.no), v.label, v.label, v.category, v.unit, v.target, v.reason, v.types, 'LGU'
FROM (VALUES
  (652, 'Share of the LGU budget allocated to health', 'Leadership and governance', 'percent', NULL::double precision, 'The source states no national target.', ARRAY['province', 'city']),
  (656, 'Working local health board', 'Leadership and governance', 'yes_no', 100, NULL, ARRAY['province', 'city', 'municipality']),
  (658, 'Accredited Konsulta providers', 'Every Filipino experiences health and well-being', 'count', NULL, 'The source has not set a target.', ARRAY['province', 'city', 'municipality']),
  (659, 'Fully immunized children', 'Safe, high-quality and people-centered services', 'percent', 95, NULL, ARRAY['province', 'city', 'municipality']),
  (660, 'At least four prenatal check-ups', 'Safe, high-quality and people-centered services', 'percent', 88.2, NULL, ARRAY['province', 'city', 'municipality']),
  (662, 'TB cases notified', 'Safe, high-quality and people-centered services', 'per_100k', NULL, 'The target in the source is in a different unit, so no comparison is made.', ARRAY['province', 'city', 'municipality']),
  (670, 'Disaster risk management for health in place', 'Ready for health crises and emergencies', 'yes_no', 100, NULL, ARRAY['province', 'city', 'municipality'])
) AS v(no, label, category, unit, target, reason, types)
CROSS JOIN public.dim_dataset d
WHERE d.slug = 'lgu-hsc-2024' AND NOT EXISTS (SELECT 1 FROM public.hsc_indicator);

-- 0102803 is left out on purpose: an LGU with no scorecard for the year.
INSERT INTO public.hsc_lgu (dataset_id, source_code, lgu_type, geo_code, node_code, region_code, province_code)
SELECT d.dataset_id, p.geo_code, p.lgu_type, p.geo_code, p.node_code, p.region_code, p.province_code
FROM seed_place p CROSS JOIN public.dim_dataset d
WHERE d.slug = 'lgu-hsc-2024' AND p.geo_code <> '0102803' AND NOT EXISTS (SELECT 1 FROM public.hsc_lgu);

INSERT INTO public.hsc_result (lgu_id, indicator_id, result_status, result_value)
SELECT l.id, i.id,
  CASE WHEN k.a < 6 THEN 'not_reported' WHEN k.a < 8 THEN 'not_applicable' ELSE 'reported' END,
  CASE WHEN k.a < 8 THEN NULL
       WHEN i.unit = 'yes_no' THEN CASE WHEN k.b < 75 THEN 100 ELSE 0 END
       WHEN i.unit = 'count' THEN k.b % 12
       WHEN i.unit = 'per_100k' THEN 100 + k.b * 4
       WHEN i.indicator_no = 652 THEN 5 + k.b / 5.0
       WHEN k.a > 95 THEN 100 + k.b
       ELSE 40 + k.b * 0.6 END
FROM public.hsc_lgu l
JOIN public.hsc_indicator i ON i.dataset_id = l.dataset_id AND l.lgu_type = ANY (i.lgu_types)
CROSS JOIN LATERAL (SELECT pg_temp.pick(l.geo_code || i.indicator_no) AS a, pg_temp.pick(i.indicator_no || 'v' || l.geo_code) AS b) k
WHERE NOT EXISTS (SELECT 1 FROM public.hsc_result);

-- 01029 has no items and 01033 starts in 2027 on purpose: the two ways a plan can be incomplete.
INSERT INTO public.liph_plan (dataset_id, source_code, plan_name, geo_code, node_code, region_code, province_code)
SELECT d.dataset_id, COALESCE(p.node_code, p.geo_code), trim(p.geo_name), p.geo_code, p.node_code, p.region_code, p.province_code
FROM seed_place p CROSS JOIN public.dim_dataset d
WHERE d.slug = 'liph-2026-2028' AND p.lgu_type <> 'municipality' AND NOT EXISTS (SELECT 1 FROM public.liph_plan);

-- Each breakdown divides the same total: hundreds of items, in shares that add up to 100.
INSERT INTO public.liph_item_count (plan_id, plan_year, breakdown, category_no, label, n_items)
SELECT t.id, t.y, v.breakdown, v.no, v.label, t.hundreds * v.share
FROM (
  SELECT l.id, l.geo_code, y, 2 + pg_temp.pick(l.geo_code || y) AS hundreds
  FROM public.liph_plan l CROSS JOIN generate_series(2026, 2028) y
  WHERE l.geo_code <> '01029' AND NOT (l.geo_code = '01033' AND y = 2026)
    AND (l.geo_code LIKE '010%' OR (pg_temp.pick('none' || l.geo_code) >= 15 AND pg_temp.pick('y' || l.geo_code || y) >= 8))
) t
JOIN (VALUES
  ('all', 0, 'All items', 100),
  ('payer', 1, 'Province or independent city', 30), ('payer', 2, 'Municipality or component city', 38),
  ('payer', 3, 'DOH Central Office', 10), ('payer', 4, 'DOH regional office or MOH-BARMM', 9),
  ('payer', 5, 'PhilHealth', 4), ('payer', 6, 'Other sources', 3), ('payer', 7, 'No funding source yet', 6),
  ('program', 1, 'Local health systems development', 12), ('program', 2, 'Public health programs', 48),
  ('program', 6, 'Health facility development and regulation', 15), ('program', 7, 'Medicines, supply chain and logistics', 25),
  ('expense', 1, 'Buildings and equipment (capital outlay)', 11), ('expense', 2, 'Salaries and benefits (personal services)', 9),
  ('expense', 3, 'Supplies, training and other running costs', 80)
) AS v(breakdown, no, label, share) ON true
WHERE NOT EXISTS (SELECT 1 FROM public.liph_item_count);

-- Made-up country and region figures for the two dashboards of docs/DASHBOARD_VISUALS.md. BARMM reports no
-- FHSIS row (missing is not zero) and NCR has no barangay on the list (a real zero).
INSERT INTO public.fact_fhsis_indicator (dataset_id, geo_code, geo_level, indicator_key, breakdown, numerator, denominator, rate_pct, over_100)
SELECT d.dataset_id, v.geo_code, v.geo_level, v.indicator_key, v.breakdown, v.rate * 10, 1000, v.rate, v.rate > 100
FROM (
  SELECT g.geo_code, g.geo_level, r.indicator_key, b.breakdown,
    35 + pg_temp.pick(g.geo_code || r.indicator_key || b.breakdown) * 7 / 10 AS rate
  FROM public.dim_geo g
  CROSS JOIN public.ref_fhsis_indicator r
  CROSS JOIN (VALUES ('total'), ('male'), ('female')) b(breakdown)
  WHERE g.geo_level IN ('national', 'region') AND g.geo_code <> '19' AND r.unit LIKE 'percent%'
    AND (b.breakdown = 'total' OR r.indicator_key = 'fic')
) v
CROSS JOIN public.dim_dataset d
WHERE d.slug = 'fhsis-2025' AND NOT EXISTS (
  SELECT 1 FROM public.fact_fhsis_indicator f
  WHERE f.dataset_id = d.dataset_id AND f.geo_code = v.geo_code AND f.indicator_key = v.indicator_key AND f.breakdown = v.breakdown);

-- Twelve diseases by rate for the same places, the first of them by age and sex too (docs/ANALYTICS_VISUALS.md).
INSERT INTO public.fact_fhsis_indicator (dataset_id, geo_code, geo_level, indicator_key, breakdown, numerator, denominator, rate_pct, over_100)
SELECT d.dataset_id, v.geo_code, v.geo_level, v.indicator_key, v.breakdown, v.n, NULL, v.rate, false
FROM (
  SELECT g.geo_code, g.geo_level, r.indicator_key, 'total' AS breakdown, r.no * 400 + pg_temp.pick(g.geo_code || r.indicator_key) AS n,
    r.no * 40 + pg_temp.pick(g.geo_code || r.indicator_key) AS rate
  FROM public.dim_geo g
  CROSS JOIN (
    SELECT indicator_key, row_number() OVER (ORDER BY indicator_key) AS no
    FROM public.ref_fhsis_indicator WHERE program_area = 'morbidity' ORDER BY indicator_key LIMIT 12
  ) r
  WHERE g.geo_level IN ('national', 'region') AND g.geo_code <> '19'
  UNION ALL
  SELECT g.geo_code, g.geo_level, 'morb_01_001', b.breakdown, 20 + pg_temp.pick(g.geo_code || b.breakdown), NULL
  FROM public.dim_geo g
  CROSS JOIN (
    SELECT sex AS breakdown FROM unnest(ARRAY['male', 'female']) sex
    UNION ALL
    SELECT 'age:' || age || ':' || sex
    FROM unnest(ARRAY['0-6d', '7-28d', '29d-11m', '1-4', '5-9', '10-14', '15-19', '20-24', '25-29', '30-34', '35-39', '40-44', '45-49', '50-54', '55-59', '60plus']) age
    CROSS JOIN unnest(ARRAY['male', 'female', 'total']) sex
  ) b
  WHERE g.geo_level IN ('national', 'region') AND g.geo_code <> '19'
  UNION ALL
  -- One percentage for the smaller areas, some of them without it.
  SELECT g.geo_code, g.geo_level, 'fic', 'total', (30 + pg_temp.pick('fic' || g.geo_code) * 6 / 10) * 10, 30 + pg_temp.pick('fic' || g.geo_code) * 6 / 10
  FROM public.dim_geo g
  WHERE g.geo_level IN ('province', 'citymun') AND g.region_code <> '19' AND pg_temp.pick('gap' || g.geo_code) >= 15
) v
CROSS JOIN public.dim_dataset d
WHERE d.slug = 'fhsis-2025' AND NOT EXISTS (
  SELECT 1 FROM public.fact_fhsis_indicator f
  WHERE f.dataset_id = d.dataset_id AND f.geo_code = v.geo_code AND f.indicator_key = v.indicator_key AND f.breakdown = v.breakdown);

INSERT INTO public.fact_fhsis_workforce (dataset_id, geo_code, geo_level, cadre, lgu_hired, doh_hired, total)
SELECT d.dataset_id, g.geo_code, g.geo_level, c.cadre, c.n * 3, c.n, c.n * 4
FROM public.dim_geo g CROSS JOIN (VALUES ('physician', 20), ('nurse', 90), ('midwife', 110), ('dentist', 9)) c(cadre, n)
CROSS JOIN public.dim_dataset d
WHERE d.slug = 'fhsis-2025' AND g.geo_level IN ('national', 'region') AND g.geo_code <> '19' AND NOT EXISTS (
  SELECT 1 FROM public.fact_fhsis_workforce w
  WHERE w.dataset_id = d.dataset_id AND w.geo_code = g.geo_code AND w.cadre = c.cadre);

WITH region AS (
  SELECT g.region_code AS geo_code, count(*)::int AS n,
    CASE WHEN g.region_code = '13' THEN 0 ELSE (count(*) * (5 + pg_temp.pick('uuc' || g.region_code) / 3) / 100)::int END AS listed
  FROM public.dim_geo g WHERE g.geo_level = 'barangay' GROUP BY g.region_code
), place AS (
  SELECT geo_code, 'region'::public.geo_level_enum AS geo_level, listed, n FROM region
  UNION ALL SELECT 'PH', 'national', sum(listed)::int, sum(n)::int FROM region
)
INSERT INTO public.agg_uuc_phc_counts (dataset_id, geo_code, geo_level, n_listed, n_barangays)
SELECT d.dataset_id, p.geo_code, p.geo_level, p.listed, p.n
FROM place p CROSS JOIN public.dim_dataset d
WHERE d.slug = 'uuc-phc-2025' AND NOT EXISTS (
  SELECT 1 FROM public.agg_uuc_phc_counts a WHERE a.dataset_id = d.dataset_id AND a.geo_code = p.geo_code);

DROP FUNCTION pg_temp.pick(text);
DROP TABLE seed_place;
