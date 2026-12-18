<?php

namespace App\Services\Data6;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Disaggregated M&E report over the 45 AHP indicators: for one reporting
 * period, every indicator's total plus the splits the kpq matrix requires
 * (age band 10-14/15-19, sex, facility, district; service point for AHP001).
 *
 * Approach: each indicator has a detail rowset (record + reference date +
 * optional flag/value columns); one SQL query fetches the rows joined to
 * the demographics dimension, and the buckets are aggregated in PHP.
 * Adolescent filter (10-19 at the reference date) always applies.
 */
class ReportService
{
    use QueryFragments;

    private string $from;

    private string $to;

    private ?string $district = null;

    private ?string $facility = null;

    private ?string $gender = null;

    private ?int $ageLo = 10;

    private ?int $ageHi = 19;

    /** Memoised per report() call - see facilityUniverse()/districtUniverse(). */
    private ?array $facilityUniverse = null;

    private ?array $districtUniverse = null;

    public function report(string $from, string $to, ?string $district = null, ?string $facility = null): array
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            throw new InvalidArgumentException('Invalid report period.');
        }
        $this->from = $from;
        $this->to = $to;
        $this->district = $district;
        $this->facility = $facility;

        $out = [];
        foreach (config('data6_indicators.indicators') as $meta) {
            $out[] = $this->indicatorReport($meta);
        }

        return $out;
    }

    /**
     * Full breakdown of ONE indicator (by code), including a monthly trend.
     * Optional district/facility scope the whole deep-dive (total, trend,
     * every breakdown) to one facility/district at a time, via demogSql()'s
     * existing HAVING filter - the same mechanism IndicatorService::compute()
     * already uses for the main Indicators.vue page.
     */
    public function deepDive(string $code, string $from, string $to, ?string $district = null, ?string $facility = null): ?array
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            throw new InvalidArgumentException('Invalid report period.');
        }
        $this->from = $from;
        $this->to = $to;
        $this->district = $district;
        $this->facility = $facility;

        $meta = collect(config('data6_indicators.indicators'))->firstWhere('code', $code);
        if ($meta === null) {
            return null;
        }

        return $this->indicatorReport($meta, withTrend: true);
    }

    private function indicatorReport(array $meta, bool $withTrend = false): array
    {
        $base = [
            'code' => $meta['code'], 'key' => $meta['key'], 'label' => $meta['label'],
            'group' => $meta['group'], 'level' => $meta['level'], 'type' => $meta['type'],
            'status' => $meta['status'], 'note' => $meta['note'] ?? null,
            'no_period' => $meta['no_period'] ?? false,
        ];

        if ($meta['status'] === 'blocked') {
            return $base + ['total' => null, 'by' => []];
        }

        $spec = $this->rowsetSpec($meta['key']);
        if ($spec === null) {
            return $base + ['total' => null, 'by' => []];
        }

        $opt = [
            // age_at_end: point-in-time status indicators (rowset already
            // bounded by period end); evaluated like no-period indicators.
            'no_period' => ($meta['no_period'] ?? false) || ($spec['age_at_end'] ?? false),
            'skip_period' => $spec['skip_period'] ?? false,
            'instrument' => $spec['service_point'] ?? false,
            'flag' => $spec['mode'] === 'rate_flag',
            'val' => $spec['mode'] === 'sum',
        ];

        if ($spec['mode'] === 'rate_pair') {
            $num = $this->detailRows($spec['num'], ['flag' => false, 'val' => false] + $opt);
            $den = $this->detailRows($spec['den'], ['flag' => false, 'val' => false] + $opt);

            $by = [
                'age_band' => $this->pairBuckets($num, $den, 'age_band'),
                'sex' => $this->pairBuckets($num, $den, 'sex'),
                'facility' => $this->pairBuckets($num, $den, 'facility'),
                'district' => $this->pairBuckets($num, $den, 'district'),
            ];
            if ($spec['service_point'] ?? false) {
                $by['service_point'] = $this->pairBuckets($num, $den, 'instrument');
            }
            if ($withTrend) {
                if (! $opt['no_period'] && ! $opt['skip_period']) {
                    $by['month'] = $this->pairBuckets($num, $den, 'month');
                    $by['month_sex'] = $this->dimSexPairBuckets($num, $den, 'month');
                }
                $by['facility_sex'] = $this->dimSexPairBuckets($num, $den, 'facility');
                $by['district_sex'] = $this->dimSexPairBuckets($num, $den, 'district');
                $by['facility_age'] = $this->dimAgePairBuckets($num, $den, 'facility');
            }

            return $base + ['total' => $this->pairBucket($num, $den), 'by' => $by];
        }

        $rows = $this->detailRows($spec['sql'], $opt);

        $agg = fn (array $subset) => $this->aggregate($subset, $spec['mode']);
        $by = [
            'age_band' => $this->buckets($rows, 'age_band', $agg),
            'sex' => $this->buckets($rows, 'sex', $agg),
            'facility' => $this->buckets($rows, 'facility', $agg),
            'district' => $this->buckets($rows, 'district', $agg),
        ];
        if ($spec['service_point'] ?? false) {
            $by['service_point'] = $this->buckets($rows, 'instrument', $agg);
        }
        if ($withTrend) {
            if (! $opt['no_period'] && ! ($opt['skip_period'] ?? false)) {
                $by['month'] = $this->monthTrend($rows, $agg, $spec['mode']);
                $by['month_sex'] = $this->dimBySex($rows, 'month', $agg);
            }
            $by['facility_sex'] = $this->dimBySex($rows, 'facility', $agg);
            $by['district_sex'] = $this->dimBySex($rows, 'district', $agg);
            if ($spec['service_point'] ?? false) {
                $by['service_point_sex'] = $this->dimBySex($rows, 'instrument', $agg);
            }
            $by['facility_age'] = $this->dimByAgeBand($rows, 'facility', $agg);
        }

        return $base + ['total' => $agg($rows), 'by' => $by];
    }

    // ------------------------------------------------------------------
    // Detail-row fetching and PHP aggregation
    // ------------------------------------------------------------------

    /**
     * Wraps a rowset (record, ref_date [, flag][, val][, instrument]) with
     * the demog join, adolescent age filter, period filter, and dimension
     * columns; returns plain arrays.
     */
    private function detailRows(string $rowset, array $opt): array
    {
        [$demog, $bind] = $this->demogSql();
        $noPeriod = $opt['no_period'] ?? false;
        $refExpr = $noPeriod ? "'{$this->to}'" : 'b.ref_date';
        $period = ($noPeriod || ($opt['skip_period'] ?? false)) ? '1 = 1' : $this->periodCond('b.ref_date');
        $age = $this->ageCond($refExpr);
        $flagCol = ($opt['flag'] ?? false) ? 'COALESCE(b.flag, 0)' : '0';
        $valCol = ($opt['val'] ?? false) ? 'COALESCE(b.val, 0)' : '0';
        $instCol = ($opt['instrument'] ?? false) ? ', b.instrument' : '';

        $rows = DB::select("
            WITH demog AS ({$demog}), base AS ({$rowset})
            SELECT b.record,
                   b.ref_date,
                   COALESCE(NULLIF(d.facility, ''), 'Unknown') AS facility,
                   COALESCE(NULLIF(d.district, ''), 'Unknown') AS district,
                   CASE d.gender WHEN '1' THEN 'Male' WHEN '2' THEN 'Female' ELSE 'Unknown' END AS sex,
                   CASE WHEN TIMESTAMPDIFF(YEAR, d.dob, {$refExpr}) BETWEEN 10 AND 14 THEN '10-14'
                        WHEN TIMESTAMPDIFF(YEAR, d.dob, {$refExpr}) BETWEEN 15 AND 19 THEN '15-19'
                        ELSE 'Other' END AS age_band,
                   {$flagCol} AS flag,
                   {$valCol} AS val
                   {$instCol}
            FROM base b
            JOIN demog d ON d.record = b.record
            WHERE {$period} AND {$age}
        ", $bind);

        return array_map(function ($r) {
            $row = (array) $r;
            $row['month'] = is_string($row['ref_date'] ?? null) ? substr($row['ref_date'], 0, 7) : 'all-time';

            return $row;
        }, $rows);
    }

    private function aggregate(array $rows, string $mode): array
    {
        return match ($mode) {
            'distinct' => ['value' => count(array_unique(array_column($rows, 'record')))],
            'row' => ['value' => count($rows)],
            'sum' => ['value' => (int) array_sum(array_column($rows, 'val'))],
            'rate_flag' => $this->flagRate($rows),
            default => ['value' => null],
        };
    }

    private function flagRate(array $rows): array
    {
        $den = count($rows);
        $num = count(array_filter($rows, fn ($r) => (int) $r['flag'] === 1));

        return [
            'value' => $den > 0 ? round($num / $den * 100, 1) : null,
            'numerator' => $num,
            'denominator' => $den,
        ];
    }

    /**
     * Month buckets for the trend chart, each carrying a `cumulative` value
     * alongside the plain monthly value:
     *  - distinct: a running UNION of records seen so far (so it reconciles
     *    exactly to the period total by the final month) - naively summing
     *    each month's distinct count would double-count a client who
     *    returns in a later month.
     *  - sum / row: a plain running total (accurate as-is, since those
     *    modes count events, not deduplicated clients).
     */
    private function monthTrend(array $rows, callable $agg, string $mode): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[$row['month'] ?? 'Unknown'][] = $row;
        }
        ksort($groups);

        $seen = [];
        $running = 0;
        $out = [];
        foreach ($groups as $label => $subset) {
            $bucket = ['label' => (string) $label] + $agg($subset);

            if ($mode === 'distinct') {
                foreach ($subset as $row) {
                    $seen[$row['record']] = true;
                }
                $bucket['cumulative'] = count($seen);
            } elseif ($mode === 'sum') {
                $running += (int) array_sum(array_column($subset, 'val'));
                $bucket['cumulative'] = $running;
            } elseif ($mode === 'row') {
                $running += count($subset);
                $bucket['cumulative'] = $running;
            }

            $out[] = $bucket;
        }

        return $out;
    }

    /**
     * Value split by sex for one dimension (month, facility, district,
     * instrument), for a grouped male/female chart alongside the plain
     * single-series breakdown of that same dimension.
     */
    private function dimBySex(array $rows, string $dim, callable $agg): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[$row[$dim] ?? 'Unknown'][$row['sex'] ?? 'Unknown'][] = $row;
        }
        ksort($groups);

        $out = [];
        foreach ($groups as $label => $bySex) {
            $out[] = [
                'label' => (string) $label,
                'male' => $agg($bySex['Male'] ?? [])['value'] ?? 0,
                'female' => $agg($bySex['Female'] ?? [])['value'] ?? 0,
            ];
        }

        return $out;
    }

    /** Same as dimBySex, for rate indicators built from a numerator/denominator pair. */
    private function dimSexPairBuckets(array $num, array $den, string $dim): array
    {
        $labels = array_unique(array_column($den, $dim));
        sort($labels);

        $out = [];
        foreach ($labels as $label) {
            $bucket = ['label' => (string) $label];
            foreach (['Male' => 'male', 'Female' => 'female'] as $sexLabel => $key) {
                $n = array_filter($num, fn ($r) => $r[$dim] === $label && $r['sex'] === $sexLabel);
                $d = array_filter($den, fn ($r) => $r[$dim] === $label && $r['sex'] === $sexLabel);
                $bucket[$key] = $this->pairBucket($n, $d)['value'];
            }
            $out[] = $bucket;
        }

        return $out;
    }

    /**
     * Same shape as dimBySex, split by age band (10-14 / 15-19) instead of
     * sex. Rows are already adolescent-filtered (10-19) by detailRows()'s
     * ageCond(), so `age_band` can only ever be '10-14' or '15-19' - there
     * is no third bucket to silently drop here.
     */
    private function dimByAgeBand(array $rows, string $dim, callable $agg): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[$row[$dim] ?? 'Unknown'][$row['age_band'] ?? 'Unknown'][] = $row;
        }
        ksort($groups);

        $out = [];
        foreach ($groups as $label => $byAge) {
            $out[] = [
                'label' => (string) $label,
                'a10_14' => $agg($byAge['10-14'] ?? [])['value'] ?? 0,
                'a15_19' => $agg($byAge['15-19'] ?? [])['value'] ?? 0,
            ];
        }

        return $out;
    }

    /** Same as dimByAgeBand, for rate indicators built from a numerator/denominator pair. */
    private function dimAgePairBuckets(array $num, array $den, string $dim): array
    {
        $labels = array_unique(array_column($den, $dim));
        sort($labels);

        $out = [];
        foreach ($labels as $label) {
            $bucket = ['label' => (string) $label];
            foreach (['10-14' => 'a10_14', '15-19' => 'a15_19'] as $ageLabel => $key) {
                $n = array_filter($num, fn ($r) => $r[$dim] === $label && $r['age_band'] === $ageLabel);
                $d = array_filter($den, fn ($r) => $r[$dim] === $label && $r['age_band'] === $ageLabel);
                $bucket[$key] = $this->pairBucket($n, $d)['value'];
            }
            $out[] = $bucket;
        }

        return $out;
    }

    private function buckets(array $rows, string $dim, callable $agg): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[$row[$dim] ?? 'Unknown'][] = $row;
        }
        // age_band, sex, facility and district are all known, fixed
        // categories within the current filters. Without this, a category
        // with zero occurrences (e.g. zero maternal deaths at a facility, or
        // in the 10-14 band) has no entry at all, and the report page can't
        // tell that apart from "not computable" - both render as a dash.
        // Filling the known categories in with an empty subset (-> a real 0)
        // fixes that; `+=` only adds keys not already present, so a category
        // that did occur keeps its real rows.
        $groups += match ($dim) {
            'age_band' => ['10-14' => [], '15-19' => []],
            'sex' => ['Male' => [], 'Female' => []],
            'facility' => array_fill_keys($this->facilityUniverse(), []),
            'district' => array_fill_keys($this->districtUniverse(), []),
            default => [],
        };
        ksort($groups);

        $out = [];
        foreach ($groups as $label => $subset) {
            $out[] = ['label' => (string) $label] + $agg($subset);
        }

        return $out;
    }

    /** Every facility with an eligible adolescent under the current district/facility filters - the "columns" the Indicator x facility grid must always show, even at zero. */
    private function facilityUniverse(): array
    {
        return $this->facilityUniverse ??= $this->dimUniverse('facility');
    }

    /** Same as facilityUniverse(), for district. */
    private function districtUniverse(): array
    {
        return $this->districtUniverse ??= $this->dimUniverse('district');
    }

    private function dimUniverse(string $col): array
    {
        [$demog, $bind] = $this->demogSql();
        $rows = DB::select("
            SELECT DISTINCT COALESCE(NULLIF({$col}, ''), 'Unknown') AS label
            FROM ({$demog}) d
            ORDER BY label
        ", $bind);

        return array_column($rows, 'label');
    }

    private function pairBucket(array $num, array $den): array
    {
        $n = count(array_unique(array_column($num, 'record')));
        $d = count(array_unique(array_column($den, 'record')));

        return [
            'value' => $d > 0 ? round($n / $d * 100, 1) : null,
            'numerator' => $n,
            'denominator' => $d,
        ];
    }

    private function pairBuckets(array $num, array $den, string $dim): array
    {
        $labels = array_unique(array_merge(array_column($num, $dim), array_column($den, $dim)));
        sort($labels);

        $out = [];
        foreach ($labels as $label) {
            $out[] = ['label' => (string) $label] + $this->pairBucket(
                array_filter($num, fn ($r) => $r[$dim] === $label),
                array_filter($den, fn ($r) => $r[$dim] === $label),
            );
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // Rowset SQL per indicator key
    // ------------------------------------------------------------------

    private function rowsetSpec(string $key): ?array
    {
        $enc = $this->encountersSql();
        $dateRe = self::$DATE_RE;
        $numRe = self::$NUM_RE;

        $hts = fn () => $this->pivotSql(self::$P_ALL, ['tested' => 'hts_tested', 'test_date' => 'hts_hiv_date', 'result' => 'hts_hiv_result', 'art_init' => 'hts_art_init']);
        $art = fn () => $this->pivotSql(self::$P_ALL, [
            'visit_date' => 'art_review_date', 'next_visit' => 'art_next_review_date', 'outcome' => 'art_final_outcome',
            'vl_done' => 'art_viral_load', 'vl_date' => 'art_vl_collect_date', 'vl_detected' => 'art_vl_detected', 'vl_result' => 'art_vl_result',
        ]);
        $artr = fn () => $this->pivotSql(self::$P_ALL, ['referred' => 'artr_referred', 'reg_date' => 'artr_registration_date']);
        $ancr = fn () => $this->pivotSql(self::$P_ALL, ['reg_date' => 'ancr_date', 'first_booking' => 'ancr_first_booking', 'access' => 'ancr_access', 'hiv_prior' => 'ancr_hiv_prior', 'contact_no' => 'ancr_contact_number']);
        $anc = fn () => $this->pivotSql(self::$P_ALL, ['visit_date' => 'anc_date', 'contact_no' => 'anc_contact_number']);
        $pncr = fn () => $this->pivotSql(self::$P_ALL, ['reg_date' => 'pncr_date', 'place' => 'pncr_place_of_delivery', 'baby_dob' => 'pncr_date_of_birth']);
        $pncm = fn () => $this->pivotSql(self::$P_ALL, ['visit_date' => 'pncm_visit_date', 'follow_up' => 'pncm_mother_follow_up', 'hiv_tested' => 'pncm_hiv_tested']);
        $pncb = fn () => $this->pivotSql(self::$P_ALL, ['visit_date' => 'pncb_visit_date', 'infant_status' => 'pncb_infant_follow_ups']);
        $pncmRetest = fn () => $this->pivotSql(self::$P_ALL, ['visit_date' => 'pncm_visit_date', 'hiv_status' => 'hiv_status_at_delivery', 'retested' => 'mother_recieve_hiv_test']);
        $fp = fn () => $this->pivotSql(self::$P_ALL, ['visit_date' => 'fp_date', 'category' => 'fp_client_category']);
        $prepr = fn () => $this->pivotSql(self::$P_ALL, ['reg_date' => 'prepr_date', 'screened' => 'prepr_screened', 'visit_status' => 'prepr_visit_status', 'initiate' => 'prepr_prep_initiate', 'start_date' => 'prepr_prep_start_date']);
        $mh = fn () => $this->pivotSql(self::$P_ALL, ['screened' => 'mh_screening_tools', 'result' => 'mh_screening_results', 'managed' => 'mh_management_outcome', 'substance' => 'mh_substance_identified']);
        $sti = fn () => $this->pivotSql(self::$P_ALL, ['visit_date' => 'sti_visit_date', 'alt_date' => 'sti_date', 'treated' => 'sti_patient_treated']);
        $pls = fn () => $this->pivotSql(self::$P_ALL, ['session_date' => 'pls_date', 'conducted' => 'pls_session_conducted', 'sessions' => 'pls_number', 'reached' => 'pls_ado_number', 'support' => 'pls_support_conducted']);
        $ld = fn () => $this->pivotSql(self::$P_ALL, [
            'visit_date' => 'ld_date', 'outcome' => 'ld_preg_outcome', 'place' => 'ld_delivery_place_2',
            'mother_die' => 'ld_mother_die', 'newborn_die' => 'ld_newborn_die', 'pnc' => 'ld_postnatal_care',
            'hiv_status' => 'ld_hiv_status', 'breastfeeding' => 'ld_breastfeeding', 'hiv_test_bf' => 'ld_hiv_test_bf',
            'recieve_art' => 'ld_recieve_art',
        ]);
        $ldCodes = config('data6_indicators.ld.codes');

        $htsTested = "SELECT record, test_date AS ref_date FROM ({$hts()}) p WHERE p.tested = '1'";
        // HTS is a shared instrument (queried across all 3 projects), so the
        // plain pivot collapses project_id away. This dedicated version keeps
        // it, labelled as the service point, only for AHP004/005's own
        // "service point" disaggregation - not used anywhere else.
        $htsByServicePoint = fn () => "SELECT record, event_id, COALESCE(instance, 1) AS inst,
                MAX(CASE WHEN field_name = 'hts_tested' THEN value END) AS tested,
                MAX(CASE WHEN field_name = 'hts_hiv_date' THEN value END) AS test_date,
                MAX(CASE WHEN field_name = 'hts_hiv_result' THEN value END) AS result,
                CASE project_id WHEN 76 THEN 'FCH' WHEN 78 THEN 'OI/ART' WHEN 79 THEN 'OPD' END AS instrument
            FROM redcap_data6
            WHERE project_id IN (".self::$P_ALL.") AND field_name IN ('hts_tested', 'hts_hiv_date', 'hts_hiv_result')
            GROUP BY record, event_id, COALESCE(instance, 1), project_id";
        $stiHiv = fn () => $this->pivotSql(self::$P_ALL, ['tested' => 'sti_hiv_test', 'test_date' => 'sti_visit_date', 'result' => 'sti_hiv_test_result']);
        $prepHiv = fn () => $this->pivotSql(self::$P_ALL, ['tested' => 'prep_hiv_test', 'test_date' => 'prep_visit_date', 'result' => 'prep_hiv_test_results']);
        $ancHiv = fn () => $this->pivotSql(self::$P_ALL, ['result' => 'anc_hiv_test_results', 'test_date' => 'anc_date']);
        $artrHiv = fn () => $this->pivotSql(self::$P_ALL, ['first_test' => 'artr_first_hiv_test']);
        $allTests = fn (string $where) => "SELECT record, test_date AS ref_date, instrument FROM (
                SELECT record, test_date, result, 'HTS register' AS instrument FROM ({$hts()}) a WHERE a.tested = '1'
                UNION ALL
                SELECT record, test_date, result, 'STI register' FROM ({$stiHiv()}) b WHERE b.tested = '1'
                UNION ALL
                SELECT record, test_date, result, 'PrEP follow-up' FROM ({$prepHiv()}) c WHERE c.tested = '1'
                UNION ALL
                SELECT record, test_date, result, 'ANC' FROM ({$ancHiv()}) e WHERE e.result IN ('P','N')
                UNION ALL
                SELECT record, first_test AS test_date, 'P' AS result, 'OI/ART register' FROM ({$artrHiv()}) g
                WHERE g.first_test REGEXP '{$dateRe}'
            ) t {$where}";
        $vlDate = "COALESCE(NULLIF(p.vl_date, ''), p.visit_date)";
        $vlTested = "SELECT record, {$vlDate} AS ref_date FROM ({$art()}) p WHERE p.vl_done = '1'";
        $inits = "SELECT record, MIN(test_date) AS ref_date FROM ({$hts()}) p WHERE p.art_init = 'Y' AND p.test_date REGEXP '{$dateRe}' GROUP BY record";
        $deliveries = fn (string $extra) => "SELECT p.record, p.reg_date AS ref_date{$extra} FROM ({$pncr()}) p";

        return match ($key) {
            'access_clients' => ['mode' => 'distinct', 'service_point' => true,
                'sql' => "SELECT record, visit_date AS ref_date, instrument FROM ({$enc}) e"],
            'access_first' => ['mode' => 'distinct',
                'sql' => "SELECT record, MIN(visit_date) AS ref_date FROM ({$enc}) e GROUP BY record"],
            'access_repeat' => ['mode' => 'row',
                'sql' => "SELECT e.record, e.visit_date AS ref_date
                          FROM ({$enc}) e
                          JOIN (SELECT record, MIN(visit_date) AS fv FROM ({$enc}) x GROUP BY record) f ON f.record = e.record
                          WHERE e.visit_date > f.fv"],

            'hiv_tested' => ['mode' => 'distinct', 'service_point' => true,
                'sql' => "SELECT record, test_date AS ref_date, instrument FROM ({$htsByServicePoint()}) p WHERE p.tested = '1'"],
            'hiv_positive' => ['mode' => 'distinct', 'service_point' => true,
                'sql' => "SELECT record, test_date AS ref_date, instrument FROM ({$htsByServicePoint()}) p WHERE p.tested = '1' AND p.result = 'P'"],
            'hiv_positivity' => ['mode' => 'rate_pair',
                'num' => "SELECT record, test_date AS ref_date FROM ({$hts()}) p WHERE p.tested = '1' AND p.result = 'P'",
                'den' => $htsTested],
            'hiv_tested_all' => ['mode' => 'distinct', 'service_point' => true, 'sql' => $allTests('')],
            'hiv_positive_all' => ['mode' => 'distinct', 'service_point' => true, 'sql' => $allTests("WHERE t.result = 'P'")],
            'hiv_positivity_all' => ['mode' => 'rate_pair', 'service_point' => true,
                'num' => $allTests("WHERE t.result = 'P'"),
                'den' => $allTests('')],

            'art_initiated' => ['mode' => 'distinct', 'sql' => $inits],
            'art_current' => ['mode' => 'distinct', 'age_at_end' => true,
                'sql' => "SELECT record, visit_date AS ref_date FROM (
                              SELECT p.*, ROW_NUMBER() OVER (PARTITION BY p.record ORDER BY p.visit_date DESC) AS rn
                              FROM ({$art()}) p WHERE p.visit_date REGEXP '{$dateRe}' AND p.visit_date <= '{$this->to}'
                          ) l
                          WHERE l.rn = 1 AND (l.outcome IS NULL OR l.outcome NOT IN ('3','4','5','6'))
                            AND l.next_visit REGEXP '{$dateRe}' AND DATE_ADD(l.next_visit, INTERVAL 28 DAY) >= '{$this->to}'"],
            // 2026-09 client-supplied methodology - per-record check anchored to
            // artr_registration_date, evaluated as of `to`. age_at_end (same
            // flag art_current/art_ltfu use) makes ReportService age-at-`to`
            // and skip the period filter, without claiming "no date field"
            // (this indicator has dates - it just isn't period-windowed).
            // Must stay consistent with the identical query in
            // IndicatorService::artIndicators().
            'art_retention' => ['mode' => 'rate_flag', 'age_at_end' => true,
                'sql' => "
                    WITH reg AS (
                        SELECT record, MIN(reg_date) AS reg_date
                        FROM ({$artr()}) x WHERE reg_date REGEXP '{$dateRe}'
                        GROUP BY record
                    ),
                    visits AS (
                        SELECT p.*,
                               ROW_NUMBER() OVER (PARTITION BY p.record ORDER BY p.visit_date) AS rn,
                               COUNT(*) OVER (PARTITION BY p.record) AS n,
                               LAG(p.next_visit) OVER (PARTITION BY p.record ORDER BY p.visit_date) AS prev_next_visit
                        FROM ({$art()}) p
                        WHERE p.visit_date REGEXP '{$dateRe}' AND p.visit_date <= '{$this->to}'
                    ),
                    latest AS (SELECT * FROM visits WHERE rn = n)
                    SELECT l.record, l.visit_date AS ref_date,
                           CASE WHEN l.outcome = '1'
                                 AND NOT (l.n > 1 AND l.prev_next_visit REGEXP '{$dateRe}'
                                          AND DATEDIFF(l.visit_date, l.prev_next_visit) >= 28)
                                 AND l.next_visit REGEXP '{$dateRe}'
                                 AND DATE_ADD(l.next_visit, INTERVAL 28 DAY) >= '{$this->to}'
                                THEN 1 ELSE 0 END AS flag
                    FROM latest l
                    JOIN reg r ON r.record = l.record
                    WHERE DATEDIFF(l.visit_date, r.reg_date) >= 365"],
            // 2026-09 client-supplied methodology - same eligible cohort as
            // art_retention (12+ months since artr_registration_date), LTFU
            // if outcome isn't Active, OR the retrospective (n-1)-vs-n gap
            // check flags them, OR they're currently overdue vs `to`. Must
            // stay consistent with the identical query in
            // IndicatorService::artIndicators().
            'art_ltfu' => ['mode' => 'distinct', 'age_at_end' => true,
                'sql' => "
                    WITH reg AS (
                        SELECT record, MIN(reg_date) AS reg_date
                        FROM ({$artr()}) x WHERE reg_date REGEXP '{$dateRe}'
                        GROUP BY record
                    ),
                    visits AS (
                        SELECT p.*,
                               ROW_NUMBER() OVER (PARTITION BY p.record ORDER BY p.visit_date) AS rn,
                               COUNT(*) OVER (PARTITION BY p.record) AS n,
                               LAG(p.next_visit) OVER (PARTITION BY p.record ORDER BY p.visit_date) AS prev_next_visit
                        FROM ({$art()}) p
                        WHERE p.visit_date REGEXP '{$dateRe}' AND p.visit_date <= '{$this->to}'
                    ),
                    latest AS (SELECT * FROM visits WHERE rn = n)
                    SELECT l.record, l.visit_date AS ref_date
                    FROM latest l
                    JOIN reg r ON r.record = l.record
                    WHERE DATEDIFF(l.visit_date, r.reg_date) >= 365
                      AND (l.outcome IS NULL OR l.outcome NOT IN ('4', '5', '6'))
                      AND (
                        (l.outcome IS NULL OR l.outcome != '1')
                        OR (l.n > 1 AND l.prev_next_visit REGEXP '{$dateRe}'
                            AND DATEDIFF(l.visit_date, l.prev_next_visit) >= 28)
                        OR (l.next_visit REGEXP '{$dateRe}'
                            AND DATE_ADD(l.next_visit, INTERVAL 28 DAY) < '{$this->to}')
                      )"],
            'art_ti' => ['mode' => 'distinct',
                'sql' => "SELECT record, reg_date AS ref_date FROM ({$artr()}) p WHERE p.referred = '1'"],
            'art_to' => ['mode' => 'distinct',
                'sql' => "SELECT record, visit_date AS ref_date FROM ({$art()}) p WHERE p.outcome = '4'"],
            'art_died' => ['mode' => 'distinct',
                'sql' => "SELECT record, visit_date AS ref_date FROM ({$art()}) p WHERE p.outcome = '5'"],
            'art_vl_tested' => ['mode' => 'distinct', 'sql' => $vlTested],
            'art_vl_tnd' => ['mode' => 'distinct',
                'sql' => "SELECT record, {$vlDate} AS ref_date FROM ({$art()}) p WHERE p.vl_done = '1' AND p.vl_detected = '0'"],
            'art_vl_suppressed' => ['mode' => 'rate_pair',
                'num' => "SELECT record, ref_date FROM ({$this->vlLatestSql($art())}) v WHERE v.suppressed = 1",
                'den' => "SELECT record, ref_date FROM ({$this->vlLatestSql($art())}) v"],
            'art_vl_high' => ['mode' => 'distinct',
                'sql' => "SELECT record, {$vlDate} AS ref_date FROM ({$art()}) p
                          WHERE p.vl_result REGEXP '{$numRe}' AND CAST(p.vl_result AS DECIMAL(14,2)) > 1000"],

            'anc_new' => ['mode' => 'distinct',
                'sql' => "SELECT record, reg_date AS ref_date FROM ({$ancr()}) p WHERE p.first_booking = '1'"],
            // AHP019: no longer gated on a recorded delivery (pncr).
            // Denominator is everyone who accessed ANC in the period
            // (ancr_access = Yes, dated by ancr_date); flag is whether that
            // same client's highest recorded contact number (ancr or
            // continuing anc visits, any time) reached 8. Must stay
            // consistent with the identical query in
            // IndicatorService::mnchIndicators(). 2026-11-05, per M&E.
            'anc_8plus' => ['mode' => 'rate_flag',
                'sql' => "SELECT p.record, p.reg_date AS ref_date, CASE WHEN c.max_contact >= 8 THEN 1 ELSE 0 END AS flag
                          FROM ({$ancr()}) p
                          LEFT JOIN (
                              SELECT record, MAX(CASE WHEN contact_no REGEXP '{$numRe}' THEN CAST(contact_no AS UNSIGNED) ELSE 0 END) AS max_contact
                              FROM (SELECT record, contact_no FROM ({$ancr()}) a UNION ALL SELECT record, contact_no FROM ({$anc()}) b) u
                              GROUP BY record
                          ) c ON c.record = p.record
                          WHERE p.access = 'Y'"],
            'births_home' => ['mode' => 'row',
                'sql' => "SELECT p.record, p.reg_date AS ref_date FROM ({$pncr()}) p WHERE p.place IN ('2','3')"],
            'ld_births_inst' => ['mode' => 'row',
                'sql' => "SELECT p.record, p.visit_date AS ref_date FROM ({$ld()}) p WHERE p.outcome = '{$ldCodes['preg_outcome_live']}' AND p.place = '{$ldCodes['place_institutional']}'"],
            'ld_births_home' => ['mode' => 'row',
                'sql' => "SELECT p.record, p.visit_date AS ref_date FROM ({$ld()}) p WHERE p.place = '{$ldCodes['place_home']}'"],
            'ld_stillbirths' => ['mode' => 'row',
                'sql' => "SELECT p.record, p.visit_date AS ref_date FROM ({$ld()}) p WHERE p.outcome = '{$ldCodes['preg_outcome_stillbirth']}' AND p.place = '{$ldCodes['place_institutional']}'"],
            'ld_maternal_deaths' => ['mode' => 'distinct',
                'sql' => "SELECT record, visit_date AS ref_date FROM ({$ld()}) p WHERE p.mother_die = '{$ldCodes['mother_die_yes']}'"],
            'ld_neonatal_deaths' => ['mode' => 'row',
                'sql' => "SELECT p.record, p.visit_date AS ref_date FROM ({$ld()}) p WHERE p.newborn_die = '{$ldCodes['newborn_die_yes']}'"],
            'ld_pnc_72h' => ['mode' => 'rate_flag',
                'sql' => "SELECT p.record, p.visit_date AS ref_date, CASE WHEN p.pnc = '{$ldCodes['postnatal_care_yes']}' THEN 1 ELSE 0 END AS flag FROM ({$ld()}) p"],
            'neonatal_deaths' => ['mode' => 'row',
                'sql' => "SELECT b.record, b.visit_date AS ref_date
                          FROM ({$pncb()}) b
                          JOIN (SELECT record, MAX(baby_dob) AS baby_dob FROM ({$pncr()}) r WHERE baby_dob REGEXP '{$dateRe}' GROUP BY record) bd ON bd.record = b.record
                          WHERE b.infant_status = '6' AND b.visit_date REGEXP '{$dateRe}'
                            AND DATEDIFF(b.visit_date, bd.baby_dob) BETWEEN 0 AND 7"],
            'maternal_deaths' => ['mode' => 'distinct',
                'sql' => "SELECT record, visit_date AS ref_date FROM ({$pncm()}) p WHERE p.follow_up = '5'"],
            'pnc_72h' => ['mode' => 'rate_flag',
                'sql' => $deliveries(", CASE WHEN pn.record IS NOT NULL THEN 1 ELSE 0 END AS flag")."
                          LEFT JOIN (
                              SELECT DISTINCT m.record FROM ({$pncm()}) m
                              JOIN ({$pncr()}) r ON r.record = m.record
                              WHERE m.visit_date REGEXP '{$dateRe}' AND r.baby_dob REGEXP '{$dateRe}'
                                AND DATEDIFF(m.visit_date, r.baby_dob) BETWEEN 0 AND 3
                          ) pn ON pn.record = p.record"],
            'anc_first_tested' => ['mode' => 'rate_flag',
                'sql' => "SELECT record, reg_date AS ref_date, CASE WHEN hiv_prior IN ('0','1') THEN 1 ELSE 0 END AS flag
                          FROM ({$ancr()}) p WHERE p.first_booking = '1'"],
            // AHP027 (M&E, 2026-12-18): PNC mother follow-up form. Must stay
            // consistent with IndicatorService::mnchIndicators().
            'bf_retest' => ['mode' => 'rate_pair',
                'num' => "SELECT p.record, p.visit_date AS ref_date FROM ({$pncmRetest()}) p
                          WHERE p.hiv_status = 'N' AND p.retested = 'Y'",
                'den' => "SELECT p.record, p.visit_date AS ref_date FROM ({$pncmRetest()}) p
                          WHERE p.hiv_status = 'N'"],
            'art_at_delivery' => ['mode' => 'rate_flag',
                'sql' => "SELECT p.record, p.visit_date AS ref_date, CASE WHEN p.recieve_art = '{$ldCodes['recieve_art_yes']}' THEN 1 ELSE 0 END AS flag
                          FROM ({$ld()}) p WHERE p.hiv_status = '{$ldCodes['hiv_status_positive']}'"],

            'fp_new' => ['mode' => 'distinct',
                'sql' => "SELECT record, visit_date AS ref_date FROM ({$fp()}) p WHERE p.category = 'N'"],
            'fp_repeat' => ['mode' => 'distinct',
                'sql' => "SELECT record, visit_date AS ref_date FROM ({$fp()}) p WHERE p.category = 'R'"],
            'prep_screened' => ['mode' => 'distinct',
                'sql' => "SELECT record, reg_date AS ref_date FROM ({$prepr()}) p WHERE p.screened = '1'"],
            'prep_initiated' => ['mode' => 'distinct',
                'sql' => "SELECT record, COALESCE(NULLIF(start_date, ''), reg_date) AS ref_date FROM ({$prepr()}) p
                          WHERE p.visit_status = 'N' OR p.initiate = '1'"],
            'prep_continuing' => ['mode' => 'distinct',
                'sql' => "SELECT record, reg_date AS ref_date FROM ({$prepr()}) p WHERE p.visit_status IN ('C','N')"],
            'prep_discontinued' => ['mode' => 'distinct',
                'sql' => "SELECT record, reg_date AS ref_date FROM ({$prepr()}) p WHERE p.visit_status = 'D'"],

            'mh_screened' => ['mode' => 'distinct',
                'sql' => "SELECT record, NULL AS ref_date FROM ({$mh()}) p WHERE p.screened = '1'"],
            'mh_positive' => ['mode' => 'distinct',
                'sql' => "SELECT record, NULL AS ref_date FROM ({$mh()}) p WHERE p.result = 'P'"],
            'mh_managed' => ['mode' => 'distinct',
                'sql' => "SELECT record, NULL AS ref_date FROM ({$mh()}) p WHERE p.managed IN ('R','M','B')"],
            'su_screened' => ['mode' => 'distinct',
                'sql' => "SELECT record, NULL AS ref_date FROM ({$mh()}) p WHERE p.screened = '1' AND p.substance IN ('0','1')"],
            'su_positive' => ['mode' => 'distinct',
                'sql' => "SELECT record, NULL AS ref_date FROM ({$mh()}) p WHERE p.substance = '1'"],
            'su_managed' => ['mode' => 'distinct',
                'sql' => "SELECT record, NULL AS ref_date FROM ({$mh()}) p WHERE p.substance = '1' AND p.managed IN ('R','M','B')"],

            'sti_screened' => ['mode' => 'distinct',
                'sql' => "SELECT record, COALESCE(NULLIF(visit_date, ''), alt_date) AS ref_date FROM ({$sti()}) p"],
            'sti_treated' => ['mode' => 'distinct',
                'sql' => "SELECT record, COALESCE(NULLIF(visit_date, ''), alt_date) AS ref_date FROM ({$sti()}) p WHERE p.treated = '1'"],

            'peer_sessions' => ['mode' => 'sum',
                'sql' => "SELECT record, session_date AS ref_date,
                                 CASE WHEN sessions REGEXP '{$numRe}' THEN CAST(sessions AS UNSIGNED) ELSE 0 END AS val
                          FROM (SELECT DISTINCT record, session_date, inst, conducted, sessions FROM ({$pls()}) raw) p
                          WHERE p.conducted = '1'"],
            'peer_reached' => ['mode' => 'sum',
                'sql' => "SELECT record, session_date AS ref_date,
                                 CASE WHEN reached REGEXP '{$numRe}' THEN CAST(reached AS UNSIGNED) ELSE 0 END AS val
                          FROM (SELECT DISTINCT record, session_date, inst, conducted, reached FROM ({$pls()}) raw) p
                          WHERE p.conducted = '1'"],
            'support_groups' => ['mode' => 'row',
                'sql' => "SELECT record, session_date AS ref_date
                          FROM (SELECT DISTINCT record, session_date, inst, support FROM ({$pls()}) raw) p
                          WHERE p.support = '1'"],

            default => null,
        };
    }
}
