<?php

namespace App\Services;

class WhoGrowthChartService
{
    /** @var array<string, mixed>|null */
    protected ?array $lmsData = null;

    /**
     * Load full WHO 2006/2007 LMS datasets from JSON.
     *
     * @return array<string, mixed>
     */
    public function getLmsData(): array
    {
        if ($this->lmsData === null) {
            $path = resource_path('data/who_lms.json');
            $raw = is_file($path) ? (string) file_get_contents($path) : '{}';
            $decoded = json_decode($raw, true);
            $this->lmsData = is_array($decoded) ? $decoded : [];
        }

        return $this->lmsData;
    }

    /**
     * Load compact WHO LMS dataset for client-side live calculator.
     */
    public function getCompactLmsJson(): string
    {
        $path = resource_path('data/who_lms_compact.json');

        return is_file($path) ? (string) file_get_contents($path) : '{}';
    }

    /**
     * Calculate WHO Z-scores, SD intervals, and Indonesian nutritional interpretations.
     *
     * @return array{
     *   sex: int,
     *   gender_label: string,
     *   age_months: float,
     *   age_days: int,
     *   weight_kg: float|null,
     *   height_cm: float|null,
     *   bb_u: array<string, mixed>,
     *   pb_u: array<string, mixed>,
     *   bb_pb: array<string, mixed>
     * }
     */
    public function calculate(
        string $gender,
        int $ageYears,
        int $ageMonths,
        int $ageDays,
        ?float $weightKg,
        ?float $heightCm
    ): array {
        $sex = $this->normalizeSex($gender);
        $totalDays = max(0, (int) round(($ageYears * 365.25) + ($ageMonths * 30.4375) + $ageDays));
        $totalMonths = round($totalDays / 30.4375, 4);

        $bbU = $this->calculateWeightForAge($sex, $totalDays, $totalMonths, $weightKg);
        $pbU = $this->calculateHeightForAge($sex, $totalDays, $totalMonths, $heightCm);
        $bbPb = $this->calculateWeightForHeightOrBmi($sex, $totalDays, $totalMonths, $weightKg, $heightCm);

        return [
            'sex' => $sex,
            'gender_label' => $sex === 2 ? 'Perempuan' : 'Laki-laki',
            'age_months' => $totalMonths,
            'age_days' => $totalDays,
            'weight_kg' => $weightKg,
            'height_cm' => $heightCm,
            'bb_u' => $bbU,
            'pb_u' => $pbU,
            'bb_pb' => $bbPb,
        ];
    }

    /**
     * Render all three WHO Growth Standards PNG charts for Slides 13, 14, and 15.
     *
     * @return array{bb_u: string, pb_u: string, bb_pb: string}
     */
    public function renderChartImages(
        string $outputDir,
        string $gender,
        int $ageYears,
        int $ageMonths,
        int $ageDays,
        ?float $weightKg,
        ?float $heightCm
    ): array {
        if (! is_dir($outputDir)) {
            mkdir($outputDir, 0755, true);
        }

        $calc = $this->calculate($gender, $ageYears, $ageMonths, $ageDays, $weightKg, $heightCm);
        $sex = $calc['sex'];
        $months = $calc['age_months'];

        $bbUPath = $outputDir.'/who_bb_u_chart.png';
        $pbUPath = $outputDir.'/who_pb_u_chart.png';
        $bbPbPath = $outputDir.'/who_bb_pb_chart.png';

        $this->renderSingleChart($bbUPath, 'bb_u', $sex, $months, $weightKg, $heightCm);
        $this->renderSingleChart($pbUPath, 'pb_u', $sex, $months, $weightKg, $heightCm);
        $this->renderSingleChart($bbPbPath, 'bb_pb', $sex, $months, $weightKg, $heightCm);

        return [
            'bb_u' => $bbUPath,
            'pb_u' => $pbUPath,
            'bb_pb' => $bbPbPath,
        ];
    }

    protected function normalizeSex(string $gender): int
    {
        $upper = strtoupper(trim($gender));

        return in_array($upper, ['P', 'F', 'PEREMPUAN', 'FEMALE', '2'], true) ? 2 : 1;
    }

    /**
     * @return array<string, mixed>
     */
    protected function calculateWeightForAge(int $sex, int $totalDays, float $totalMonths, ?float $weightKg): array
    {
        if ($weightKg === null || $weightKg <= 0) {
            return ['indicator' => 'BB/U', 'z' => null, 'range' => '-', 'status' => 'Belum dihitung'];
        }

        $lms = null;
        if ($totalDays <= 1856) {
            $lms = $this->lookupInterpolated($this->getTable('wfa_0_5', $sex), (float) $totalDays);
        } elseif ($totalMonths <= 120.0) {
            $lms = $this->lookupInterpolated($this->getTable('wfa_5_10', $sex), $totalMonths);
        }

        if ($lms === null) {
            return ['indicator' => 'BB/U', 'z' => null, 'range' => 'Usia > 10 thn', 'status' => 'Gunakan IMT/U'];
        }

        $z = $this->computeWhoZScore($weightKg, $lms[0], $lms[1], $lms[2]);

        return array_merge(
            ['indicator' => 'BB/U', 'z' => round($z, 2)],
            $this->classifyWeightForAge($z)
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function calculateHeightForAge(int $sex, int $totalDays, float $totalMonths, ?float $heightCm): array
    {
        $label = $totalMonths < 24.0 ? 'PB/U' : 'TB/U';
        if ($heightCm === null || $heightCm <= 0) {
            return ['indicator' => $label, 'z' => null, 'range' => '-', 'status' => 'Belum dihitung'];
        }

        $lms = null;
        if ($totalDays <= 1856) {
            $lms = $this->lookupInterpolated($this->getTable('lhfa_0_5', $sex), (float) $totalDays);
        } elseif ($totalMonths <= 228.0) {
            $lms = $this->lookupInterpolated($this->getTable('hfa_5_19', $sex), $totalMonths);
        }

        if ($lms === null) {
            return ['indicator' => $label, 'z' => null, 'range' => '-', 'status' => 'Di luar rentang WHO'];
        }

        $z = $this->computeWhoZScore($heightCm, $lms[0], $lms[1], $lms[2]);

        return array_merge(
            ['indicator' => $label, 'z' => round($z, 2)],
            $this->classifyHeightForAge($z)
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function calculateWeightForHeightOrBmi(
        int $sex,
        int $totalDays,
        float $totalMonths,
        ?float $weightKg,
        ?float $heightCm
    ): array {
        $isOlderThanFive = $totalDays > 1856;
        $label = $isOlderThanFive ? 'IMT/U' : ($totalMonths < 24.0 ? 'BB/PB' : 'BB/TB');

        if ($weightKg === null || $weightKg <= 0 || $heightCm === null || $heightCm <= 0) {
            return ['indicator' => $label, 'z' => null, 'range' => '-', 'status' => 'Belum dihitung'];
        }

        if (! $isOlderThanFive) {
            if ($totalMonths < 24.0) {
                $table = $this->getTable('wfl_0_2', $sex);
                $lms = $this->lookupInterpolated($table, $heightCm);
            } else {
                $table = $this->getTable('wfh_2_5', $sex);
                $lms = $this->lookupInterpolated($table, $heightCm);
            }

            if ($lms === null) {
                return ['indicator' => $label, 'z' => null, 'range' => 'PB/TB di luar rentang WHO', 'status' => '-'];
            }

            $z = $this->computeWhoZScore($weightKg, $lms[0], $lms[1], $lms[2]);

            return array_merge(
                ['indicator' => $label, 'z' => round($z, 2)],
                $this->classifyWeightForLength($z)
            );
        }

        if ($totalMonths <= 228.0) {
            $bmi = $weightKg / pow($heightCm / 100.0, 2);
            $lms = $this->lookupInterpolated($this->getTable('bfa_5_19', $sex), $totalMonths);
            if ($lms !== null) {
                $z = $this->computeWhoZScore($bmi, $lms[0], $lms[1], $lms[2]);

                return array_merge(
                    ['indicator' => 'IMT/U', 'z' => round($z, 2)],
                    $this->classifyBmiForAge($z)
                );
            }
        }

        return ['indicator' => $label, 'z' => null, 'range' => '-', 'status' => 'Di luar rentang WHO'];
    }

    /**
     * Official WHO LMS Box-Cox Z-score calculation with extreme tail restriction (|Z| > 3).
     */
    public function computeWhoZScore(float $x, float $l, float $m, float $s): float
    {
        if ($x <= 0 || $m <= 0 || $s <= 0) {
            return 0.0;
        }

        if (abs($l) < 1e-9) {
            return log($x / $m) / $s;
        }

        $z = (pow($x / $m, $l) - 1.0) / ($l * $s);

        if ($z > 3.0) {
            $sd3pos = $m * pow(1.0 + $l * $s * 3.0, 1.0 / $l);
            $sd2pos = $m * pow(1.0 + $l * $s * 2.0, 1.0 / $l);
            $sd23pos = $sd3pos - $sd2pos;
            if ($sd23pos > 0) {
                $z = 3.0 + (($x - $sd3pos) / $sd23pos);
            }
        } elseif ($z < -3.0) {
            $sd3neg = $m * pow(1.0 + $l * $s * (-3.0), 1.0 / $l);
            $sd2neg = $m * pow(1.0 + $l * $s * (-2.0), 1.0 / $l);
            $sd23neg = $sd2neg - $sd3neg;
            if ($sd23neg > 0) {
                $z = -3.0 + (($x - $sd3neg) / $sd23neg);
            }
        }

        return $z;
    }

    /**
     * Inverse LMS formula: value X for a given Z-score.
     */
    public function valueAtZScore(float $z, float $l, float $m, float $s): float
    {
        if (abs($l) < 1e-9) {
            return $m * exp($s * $z);
        }

        $inner = 1.0 + ($l * $s * $z);
        if ($inner <= 0) {
            return $m;
        }

        return $m * pow($inner, 1.0 / $l);
    }

    /**
     * @return array{range: string, status: string}
     */
    protected function classifyWeightForAge(float $z): array
    {
        if ($z < -3.0) {
            return ['range' => 'Z < -3 SD', 'status' => 'Berat Badan Sangat Kurang'];
        }
        if ($z < -2.0) {
            return ['range' => '-3 SD ≤ Z < -2 SD', 'status' => 'Berat Badan Kurang'];
        }
        if ($z <= 1.0) {
            return ['range' => '-2 SD < Z < + 2 SD', 'status' => 'Normal'];
        }
        if ($z <= 2.0) {
            return ['range' => '+1 SD < Z ≤ +2 SD', 'status' => 'Risiko Berat Badan Lebih'];
        }

        return ['range' => 'Z > +2 SD', 'status' => 'Risiko Berat Badan Lebih'];
    }

    /**
     * @return array{range: string, status: string}
     */
    protected function classifyHeightForAge(float $z): array
    {
        if ($z < -3.0) {
            return ['range' => 'Z < -3 SD', 'status' => 'Sangat Pendek (Severely Stunted)'];
        }
        if ($z < -2.0) {
            return ['range' => '-3 SD ≤ Z < -2 SD', 'status' => 'Pendek (Stunted)'];
        }
        if ($z <= 2.0) {
            return ['range' => '-2 SD < Z < + 2 SD', 'status' => 'Normal'];
        }
        if ($z <= 3.0) {
            return ['range' => '+2 SD < Z ≤ +3 SD', 'status' => 'Tinggi'];
        }

        return ['range' => 'Z > +3 SD', 'status' => 'Tinggi'];
    }

    /**
     * @return array{range: string, status: string}
     */
    protected function classifyWeightForLength(float $z): array
    {
        if ($z < -3.0) {
            return ['range' => 'Z < -3 SD', 'status' => 'Gizi Buruk'];
        }
        if ($z < -2.0) {
            return ['range' => '-3 SD ≤ Z < -2 SD', 'status' => 'Gizi Kurang'];
        }
        if ($z <= 1.0) {
            return ['range' => '-2 SD < Z < + 2 SD', 'status' => 'Gizi Baik'];
        }
        if ($z <= 2.0) {
            return ['range' => '+1 SD < Z ≤ +2 SD', 'status' => 'Berisiko Gizi Lebih'];
        }
        if ($z <= 3.0) {
            return ['range' => '+2 SD < Z ≤ +3 SD', 'status' => 'Gizi Lebih'];
        }

        return ['range' => 'Z > +3 SD', 'status' => 'Obesitas'];
    }

    /**
     * @return array{range: string, status: string}
     */
    protected function classifyBmiForAge(float $z): array
    {
        if ($z < -3.0) {
            return ['range' => 'Z < -3 SD', 'status' => 'Gizi Buruk'];
        }
        if ($z < -2.0) {
            return ['range' => '-3 SD ≤ Z < -2 SD', 'status' => 'Gizi Kurang'];
        }
        if ($z <= 1.0) {
            return ['range' => '-2 SD < Z < + 2 SD', 'status' => 'Gizi Baik'];
        }
        if ($z <= 2.0) {
            return ['range' => '+1 SD < Z ≤ +2 SD', 'status' => 'Gizi Lebih'];
        }

        return ['range' => 'Z > +2 SD', 'status' => 'Obesitas'];
    }

    /**
     * @return array<string, array{0: float, 1: float, 2: float}>
     */
    protected function getTable(string $tableName, int $sex): array
    {
        $data = $this->getLmsData();

        return $data[$tableName][(string) $sex] ?? [];
    }

    /**
     * @param  array<int|string, array{0: float, 1: float, 2: float}>  $table
     * @return array{0: float, 1: float, 2: float}|null
     */
    protected function lookupInterpolated(array $table, float $targetKey): ?array
    {
        if ($table === []) {
            return null;
        }

        $numericMap = [];
        foreach ($table as $rawKey => $lms) {
            $numericMap[(string) $rawKey] = $lms;
        }

        $keys = array_map('floatval', array_keys($numericMap));
        sort($keys);
        $lastKey = $keys[count($keys) - 1];

        if ($targetKey < $keys[0] - 0.5 || $targetKey > $lastKey + 0.5) {
            return null;
        }

        $clamped = max($keys[0], min($lastKey, $targetKey));

        $lowIdx = 0;
        $highIdx = count($keys) - 1;
        while ($lowIdx <= $highIdx) {
            $mid = intdiv($lowIdx + $highIdx, 2);
            if (abs($keys[$mid] - $clamped) < 1e-6) {
                return $this->resolveTableEntry($numericMap, $keys[$mid]);
            }
            if ($keys[$mid] < $clamped) {
                $lowIdx = $mid + 1;
            } else {
                $highIdx = $mid - 1;
            }
        }

        $upperIdx = min(count($keys) - 1, max(0, $lowIdx));
        $lowerIdx = max(0, $upperIdx - 1);
        $kLow = $keys[$lowerIdx];
        $kHigh = $keys[$upperIdx];

        $vLow = $this->resolveTableEntry($numericMap, $kLow);
        $vHigh = $this->resolveTableEntry($numericMap, $kHigh);
        if ($vLow === null || $vHigh === null || abs($kHigh - $kLow) < 1e-9) {
            return $vLow ?? $vHigh;
        }

        $ratio = ($clamped - $kLow) / ($kHigh - $kLow);

        return [
            $vLow[0] + $ratio * ($vHigh[0] - $vLow[0]),
            $vLow[1] + $ratio * ($vHigh[1] - $vLow[1]),
            $vLow[2] + $ratio * ($vHigh[2] - $vLow[2]),
        ];
    }

    /**
     * @param  array<string, array{0: float, 1: float, 2: float}>  $numericMap
     * @return array{0: float, 1: float, 2: float}|null
     */
    protected function resolveTableEntry(array $numericMap, float $num): ?array
    {
        if (abs($num - round($num)) < 1e-6) {
            $intKey = (string) (int) round($num);
            if (isset($numericMap[$intKey])) {
                return $numericMap[$intKey];
            }
        }

        $decKey = number_format($num, 1, '.', '');
        if (isset($numericMap[$decKey])) {
            return $numericMap[$decKey];
        }

        return $numericMap[(string) $num] ?? null;
    }

    protected function renderSingleChart(
        string $outputPath,
        string $chartKind,
        int $sex,
        float $ageMonths,
        ?float $weightKg,
        ?float $heightCm
    ): void {
        if (! function_exists('imagecreatetruecolor')) {
            return;
        }

        $spec = $this->buildChartSpec($chartKind, $sex, $ageMonths, $weightKg, $heightCm);
        $w = 1280;
        $h = 900;
        $im = imagecreatetruecolor($w, $h);
        if ($im === false) {
            return;
        }

        imageantialias($im, true);

        $white = imagecolorallocate($im, 255, 255, 255);
        $black = imagecolorallocate($im, 0, 0, 0);
        $themeRgb = $sex === 2 ? [200, 75, 136] : [26, 118, 168];
        $themeClr = imagecolorallocate($im, $themeRgb[0], $themeRgb[1], $themeRgb[2]);
        $titleBlue = imagecolorallocate($im, $sex === 2 ? 190 : 34, $sex === 2 ? 60 : 120, $sex === 2 ? 128 : 172);
        $gridMajor = imagecolorallocate($im, 145, 155, 165);
        $gridMinor = imagecolorallocate($im, 212, 218, 224);
        $gridYear = imagecolorallocate($im, 70, 80, 90);
        $curveMaroon = imagecolorallocate($im, 156, 44, 44);
        $curveGreen = imagecolorallocate($im, 42, 122, 66);
        $curveAmber = imagecolorallocate($im, 182, 110, 42);
        $dotRed = imagecolorallocate($im, 232, 20, 20);
        $dotBorder = imagecolorallocate($im, 110, 0, 0);

        imagefill($im, 0, 0, $white);

        $fontReg = $this->findFont(false);
        $fontBold = $this->findFont(true);

        // Header above frame
        $frameX1 = 44;
        $frameY1 = 110;
        $frameX2 = 1236;
        $frameY2 = 846;

        $this->drawText($im, $fontBold, 27, $frameX1 + 65, 58, $titleBlue, $spec['title']);
        imageline($im, 8, 70, 505, 70, $titleBlue);
        $this->drawText($im, $fontReg, 14, $frameX1 + 65, 93, $black, $spec['subtitle']);

        // WHO emblem & text on top right
        $whoCx = 1045;
        $whoCy = 66;
        imageellipse($im, $whoCx, $whoCy, 42, 42, $black);
        imageellipse($im, $whoCx, $whoCy, 28, 28, $black);
        imageline($im, $whoCx, $whoCy - 21, $whoCx, $whoCy + 21, $black);
        imageline($im, $whoCx - 21, $whoCy, $whoCx + 21, $whoCy, $black);
        $this->drawText($im, $fontBold, 12, 1076, 63, $black, 'World Health');
        $this->drawText($im, $fontBold, 12, 1076, 81, $black, 'Organization');

        // Colored outer frame
        imagefilledrectangle($im, $frameX1, $frameY1, $frameX2, $frameY2, $themeClr);

        // White plot area inside frame
        $plotX1 = $frameX1 + 88;
        $plotY1 = $frameY1 + 26;
        $plotX2 = $frameX2 - 58;
        $plotY2 = $frameY2 - 64;
        $plotW = $plotX2 - $plotX1;
        $plotH = $plotY2 - $plotY1;

        imagefilledrectangle($im, $plotX1, $plotY1, $plotX2, $plotY2, $white);

        $xMin = (float) $spec['x_min'];
        $xMax = (float) $spec['x_max'];
        $yMin = (float) $spec['y_min'];
        $yMax = (float) $spec['y_max'];

        $mapX = static fn (float $x): int => (int) round($plotX1 + (($x - $xMin) / ($xMax - $xMin)) * $plotW);
        $mapY = static fn (float $y): int => (int) round($plotY2 - (($y - $yMin) / ($yMax - $yMin)) * $plotH);

        // Horizontal gridlines (minor then major)
        $yMinor = (float) $spec['y_minor'];
        for ($yv = $yMin; $yv <= $yMax + 1e-6; $yv += $yMinor) {
            $py = $mapY($yv);
            imageline($im, $plotX1, $py, $plotX2, $py, $gridMinor);
        }

        $yMajor = (float) $spec['y_major'];
        $yTickMax = (float) ($spec['y_tick_max'] ?? $yMax);
        for ($yv = $yMin; $yv <= $yTickMax + 1e-6; $yv += $yMajor) {
            $py = $mapY($yv);
            imageline($im, $plotX1, $py, $plotX2, $py, $gridMajor);
            $label = (string) (abs($yv - round($yv)) < 1e-6 ? (int) round($yv) : round($yv, 1));
            $this->drawText($im, $fontBold, 11, $plotX1 - 34, $py + 4, $white, $label);
            $this->drawText($im, $fontBold, 11, $plotX2 + 12, $py + 4, $white, $label);
        }

        // Vertical gridlines
        $xMinor = (float) $spec['x_minor'];
        for ($xv = $xMin; $xv <= $xMax + 1e-6; $xv += $xMinor) {
            $px = $mapX($xv);
            imageline($im, $px, $plotY1, $px, $plotY2, $gridMinor);
        }

        foreach ($spec['x_ticks'] as $tick) {
            $px = $mapX((float) $tick['val']);
            $isYear = ! empty($tick['major']);
            if ($isYear) {
                imagesetthickness($im, 2);
                imageline($im, $px, $plotY1, $px, $plotY2, $gridYear);
                imagesetthickness($im, 1);
            } else {
                imageline($im, $px, $plotY1, $px, $plotY2, $gridMajor);
            }

            if (! empty($tick['label'])) {
                $txOffset = ! empty($tick['major']) ? -20 : -6;
                $yOff = ! empty($tick['major']) ? ($plotY2 + 30) : ($plotY2 + 17);
                $this->drawText($im, $fontBold, ! empty($tick['major']) ? 11 : 10, $px + $txOffset, $yOff, $white, (string) $tick['label']);
            }
        }

        // Axis labels in white
        if (! empty($spec['x_prefix'])) {
            $this->drawText($im, $fontBold, 10, $frameX1 + 18, $plotY2 + 17, $white, (string) $spec['x_prefix']);
        }
        $this->drawTextCentered($im, $fontBold, 14, ($plotX1 + $plotX2) / 2, $frameY2 - 14, $white, $spec['x_title']);
        $this->drawVerticalTextCentered($im, $fontBold, 14, $frameX1 + 32, ($plotY1 + $plotY2) / 2, $white, $spec['y_title']);

        // Plot WHO LMS Z-score curves
        $curveOrder = $spec['z_lines'];
        $rightCurvePad = 24;
        $curveXMax = $xMax - (($xMax - $xMin) * 0.022);

        foreach ($curveOrder as $zVal) {
            $clr = match ($zVal) {
                3, -3 => $black,
                2, -2 => $curveMaroon,
                1, -1 => $curveAmber,
                default => $curveGreen,
            };

            $points = [];
            $steps = 120;
            for ($i = 0; $i <= $steps; $i++) {
                $xVal = $xMin + (($curveXMax - $xMin) * ($i / $steps));
                $lms = $this->lookupInterpolated($spec['table'], $xVal * $spec['table_key_scale']);
                if ($lms === null) {
                    continue;
                }
                $yVal = $this->valueAtZScore((float) $zVal, $lms[0], $lms[1], $lms[2]);
                if ($yVal < $yMin || $yVal > $yMax) {
                    continue;
                }
                $points[] = [$mapX($xVal), $mapY($yVal)];
            }

            if (count($points) >= 2) {
                imagesetthickness($im, $zVal === 0 ? 3 : 2);
                for ($i = 1; $i < count($points); $i++) {
                    imageline($im, $points[$i - 1][0], $points[$i - 1][1], $points[$i][0], $points[$i][1], $clr);
                }
                imagesetthickness($im, 1);

                $lastPt = end($points);
                $zLabel = $zVal > 0 ? (string) $zVal : (string) $zVal;
                $this->drawText($im, $fontBold, 12, $lastPt[0] + 6, $lastPt[1] + 5, $clr, $zLabel);
            }
        }

        // Plot border around white plot area
        imagerectangle($im, $plotX1, $plotY1, $plotX2, $plotY2, $black);

        // Plot patient red dot
        if ($spec['pt_x'] !== null && $spec['pt_y'] !== null) {
            $pxVal = max($xMin, min($xMax, (float) $spec['pt_x']));
            $pyVal = max($yMin, min($yMax, (float) $spec['pt_y']));
            $dotX = $mapX($pxVal);
            $dotY = $mapY($pyVal);
            imagefilledellipse($im, $dotX, $dotY, 22, 22, $dotBorder);
            imagefilledellipse($im, $dotX, $dotY, 18, 18, $dotRed);
        }

        // Bottom right footer
        $this->drawText($im, $fontReg, 11, $frameX2 - 225, $frameY2 + 24, $black, 'WHO Child Growth Standards');

        imagepng($im, $outputPath);
        imagedestroy($im);
    }

    /**
     * Build axis, table, and point specification for a WHO chart.
     *
     * @return array<string, mixed>
     */
    protected function buildChartSpec(
        string $chartKind,
        int $sex,
        float $ageMonths,
        ?float $weightKg,
        ?float $heightCm
    ): array {
        $sexLabel = $sex === 2 ? 'GIRLS' : 'BOYS';

        if ($chartKind === 'bb_u') {
            if ($ageMonths <= 24.0) {
                return [
                    'title' => "Weight-for-age {$sexLabel}",
                    'subtitle' => 'Birth to 2 years (z-scores)',
                    'x_min' => 0,
                    'x_max' => 24,
                    'x_minor' => 0.5,
                    'x_prefix' => 'Months',
                    'x_title' => 'Age (completed months and years)',
                    'x_ticks' => $this->build0To24MonthTicks(),
                    'y_min' => 2,
                    'y_max' => 17.6,
                    'y_tick_max' => 17,
                    'y_major' => 1,
                    'y_minor' => 0.2,
                    'y_title' => 'Weight (kg)',
                    'z_lines' => [3, 2, 0, -2, -3],
                    'table' => $this->getTable('wfa_0_5', $sex),
                    'table_key_scale' => 30.4375,
                    'pt_x' => $ageMonths,
                    'pt_y' => $weightKg,
                ];
            }

            if ($ageMonths <= 60.0) {
                return [
                    'title' => "Weight-for-age {$sexLabel}",
                    'subtitle' => '2 to 5 years (z-scores)',
                    'x_min' => 24,
                    'x_max' => 60,
                    'x_minor' => 1,
                    'x_prefix' => 'Months',
                    'x_title' => 'Age (completed months and years)',
                    'x_ticks' => $this->build24To60MonthTicks(),
                    'y_min' => 8,
                    'y_max' => 28,
                    'y_major' => 2,
                    'y_minor' => 0.5,
                    'y_title' => 'Weight (kg)',
                    'z_lines' => [3, 2, 0, -2, -3],
                    'table' => $this->getTable('wfa_0_5', $sex),
                    'table_key_scale' => 30.4375,
                    'pt_x' => $ageMonths,
                    'pt_y' => $weightKg,
                ];
            }

            return [
                'title' => "Weight-for-age {$sexLabel}",
                'subtitle' => '5 to 10 years (z-scores)',
                'x_min' => 60,
                'x_max' => 120,
                'x_minor' => 3,
                'x_prefix' => 'Years',
                'x_title' => 'Age (completed years)',
                'x_ticks' => $this->buildYearRangeTicks(60, 120),
                'y_min' => 12,
                'y_max' => 52,
                'y_major' => 4,
                'y_minor' => 1,
                'y_title' => 'Weight (kg)',
                'z_lines' => [3, 2, 0, -2, -3],
                'table' => $this->getTable('wfa_5_10', $sex),
                'table_key_scale' => 1.0,
                'pt_x' => min(120.0, $ageMonths),
                'pt_y' => $weightKg,
            ];
        }

        if ($chartKind === 'pb_u') {
            if ($ageMonths <= 24.0) {
                return [
                    'title' => "Length-for-age {$sexLabel}",
                    'subtitle' => 'Birth to 2 years (z-scores)',
                    'x_min' => 0,
                    'x_max' => 24,
                    'x_minor' => 0.5,
                    'x_prefix' => 'Months',
                    'x_title' => 'Age (completed months and years)',
                    'x_ticks' => $this->build0To24MonthTicks(),
                    'y_min' => 45,
                    'y_max' => 97.5,
                    'y_tick_max' => 95,
                    'y_major' => 5,
                    'y_minor' => 1,
                    'y_title' => 'Length (cm)',
                    'z_lines' => [3, 2, 0, -2, -3],
                    'table' => $this->getTable('lhfa_0_5', $sex),
                    'table_key_scale' => 30.4375,
                    'pt_x' => $ageMonths,
                    'pt_y' => $heightCm,
                ];
            }

            if ($ageMonths <= 60.0) {
                return [
                    'title' => "Height-for-age {$sexLabel}",
                    'subtitle' => '2 to 5 years (z-scores)',
                    'x_min' => 24,
                    'x_max' => 60,
                    'x_minor' => 1,
                    'x_prefix' => 'Months',
                    'x_title' => 'Age (completed months and years)',
                    'x_ticks' => $this->build24To60MonthTicks(),
                    'y_min' => 75,
                    'y_max' => 125,
                    'y_major' => 5,
                    'y_minor' => 1,
                    'y_title' => 'Height (cm)',
                    'z_lines' => [3, 2, 0, -2, -3],
                    'table' => $this->getTable('lhfa_0_5', $sex),
                    'table_key_scale' => 30.4375,
                    'pt_x' => $ageMonths,
                    'pt_y' => $heightCm,
                ];
            }

            return [
                'title' => "Height-for-age {$sexLabel}",
                'subtitle' => '5 to 19 years (z-scores)',
                'x_min' => 60,
                'x_max' => 228,
                'x_minor' => 6,
                'x_prefix' => 'Years',
                'x_title' => 'Age (completed years)',
                'x_ticks' => $this->buildYearRangeTicks(60, 228),
                'y_min' => 95,
                'y_max' => 195,
                'y_major' => 10,
                'y_minor' => 2,
                'y_title' => 'Height (cm)',
                'z_lines' => [3, 2, 0, -2, -3],
                'table' => $this->getTable('hfa_5_19', $sex),
                'table_key_scale' => 1.0,
                'pt_x' => min(228.0, $ageMonths),
                'pt_y' => $heightCm,
            ];
        }

        // bb_pb / bb_tb / imt_u
        if ($ageMonths < 24.0) {
            $ticks = [];
            for ($cm = 45; $cm <= 110; $cm += 5) {
                $ticks[] = ['val' => $cm, 'label' => (string) $cm, 'major' => false];
            }

            return [
                'title' => "Weight-for-length {$sexLabel}",
                'subtitle' => 'Birth to 2 years (z-scores)',
                'x_min' => 45,
                'x_max' => 110,
                'x_minor' => 1,
                'x_prefix' => '',
                'x_title' => 'Length (cm)',
                'x_ticks' => $ticks,
                'y_min' => 2,
                'y_max' => 24.5,
                'y_tick_max' => 24,
                'y_major' => 2,
                'y_minor' => 0.5,
                'y_title' => 'Weight (kg)',
                'z_lines' => [3, 2, 1, 0, -1, -2, -3],
                'table' => $this->getTable('wfl_0_2', $sex),
                'table_key_scale' => 1.0,
                'pt_x' => $heightCm,
                'pt_y' => $weightKg,
            ];
        }

        if ($ageMonths <= 60.0) {
            $ticks = [];
            for ($cm = 65; $cm <= 120; $cm += 5) {
                $ticks[] = ['val' => $cm, 'label' => (string) $cm, 'major' => false];
            }

            return [
                'title' => "Weight-for-height {$sexLabel}",
                'subtitle' => '2 to 5 years (z-scores)',
                'x_min' => 65,
                'x_max' => 120,
                'x_minor' => 1,
                'x_prefix' => '',
                'x_title' => 'Height (cm)',
                'x_ticks' => $ticks,
                'y_min' => 6,
                'y_max' => 30,
                'y_major' => 2,
                'y_minor' => 0.5,
                'y_title' => 'Weight (kg)',
                'z_lines' => [3, 2, 1, 0, -1, -2, -3],
                'table' => $this->getTable('wfh_2_5', $sex),
                'table_key_scale' => 1.0,
                'pt_x' => $heightCm,
                'pt_y' => $weightKg,
            ];
        }

        $bmi = ($weightKg !== null && $heightCm !== null && $heightCm > 0)
            ? ($weightKg / pow($heightCm / 100.0, 2))
            : null;

        return [
            'title' => "BMI-for-age {$sexLabel}",
            'subtitle' => '5 to 19 years (z-scores)',
            'x_min' => 60,
            'x_max' => 228,
            'x_minor' => 6,
            'x_prefix' => 'Years',
            'x_title' => 'Age (completed years)',
            'x_ticks' => $this->buildYearRangeTicks(60, 228),
            'y_min' => 11,
            'y_max' => 33,
            'y_major' => 2,
            'y_minor' => 0.5,
            'y_title' => 'BMI (kg/m²)',
            'z_lines' => [3, 2, 1, 0, -1, -2, -3],
            'table' => $this->getTable('bfa_5_19', $sex),
            'table_key_scale' => 1.0,
            'pt_x' => min(228.0, $ageMonths),
            'pt_y' => $bmi,
        ];
    }

    /**
     * @return list<array{val: int, label: string, major: bool}>
     */
    protected function build0To24MonthTicks(): array
    {
        $ticks = [];
        for ($m = 0; $m <= 24; $m++) {
            if ($m === 0) {
                $ticks[] = ['val' => 0, 'label' => 'Birth', 'major' => true];
            } elseif ($m === 12) {
                $ticks[] = ['val' => 12, 'label' => '1 year', 'major' => true];
            } elseif ($m === 24) {
                $ticks[] = ['val' => 24, 'label' => '2 years', 'major' => true];
            } else {
                $ticks[] = ['val' => $m, 'label' => (string) ($m % 12), 'major' => false];
            }
        }

        return $ticks;
    }

    /**
     * @return list<array{val: int, label: string, major: bool}>
     */
    protected function build24To60MonthTicks(): array
    {
        $ticks = [];
        for ($m = 24; $m <= 60; $m += 2) {
            if ($m % 12 === 0) {
                $ticks[] = ['val' => $m, 'label' => ((int) ($m / 12)).' years', 'major' => true];
            } else {
                $ticks[] = ['val' => $m, 'label' => (string) ($m % 12), 'major' => false];
            }
        }

        return $ticks;
    }

    /**
     * @return list<array{val: int, label: string, major: bool}>
     */
    protected function buildYearRangeTicks(int $minMonths, int $maxMonths): array
    {
        $ticks = [];
        for ($m = $minMonths; $m <= $maxMonths; $m += 12) {
            $ticks[] = ['val' => $m, 'label' => (string) ((int) ($m / 12)), 'major' => true];
        }

        return $ticks;
    }

    protected function findFont(bool $bold): ?string
    {
        $candidates = $bold
            ? [
                '/usr/share/fonts/truetype/noto/NotoSans-Bold.ttf',
                '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
                '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
                '/usr/share/fonts/truetype/freefont/FreeSansBold.ttf',
            ]
            : [
                '/usr/share/fonts/truetype/noto/NotoSans-Regular.ttf',
                '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf',
                '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
                '/usr/share/fonts/truetype/freefont/FreeSans.ttf',
            ];

        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    protected function drawText($im, ?string $font, int $sizePt, float $x, float $y, int $color, string $text): void
    {
        if ($font !== null && function_exists('imagettftext')) {
            imagettftext($im, $sizePt, 0, (int) round($x), (int) round($y), $color, $font, $text);
        } else {
            imagestring($im, $sizePt >= 14 ? 5 : 3, (int) round($x), (int) round($y - 12), $text, $color);
        }
    }

    protected function drawTextCentered($im, ?string $font, int $sizePt, float $cx, float $y, int $color, string $text): void
    {
        if ($font !== null && function_exists('imagettfbbox')) {
            $bbox = imagettfbbox($sizePt, 0, $font, $text);
            if (is_array($bbox)) {
                $tw = abs($bbox[2] - $bbox[0]);
                $this->drawText($im, $font, $sizePt, $cx - ($tw / 2), $y, $color, $text);

                return;
            }
        }

        $this->drawText($im, $font, $sizePt, $cx - (strlen($text) * 4), $y, $color, $text);
    }

    protected function drawVerticalTextCentered($im, ?string $font, int $sizePt, float $x, float $cy, int $color, string $text): void
    {
        if ($font !== null && function_exists('imagettfbbox') && function_exists('imagettftext')) {
            $bbox = imagettfbbox($sizePt, 90, $font, $text);
            if (is_array($bbox)) {
                $th = abs($bbox[5] - $bbox[1]);
                imagettftext($im, $sizePt, 90, (int) round($x), (int) round($cy + ($th / 2)), $color, $font, $text);

                return;
            }
        }

        imagestringup($im, 4, (int) round($x - 10), (int) round($cy + (strlen($text) * 4)), $text, $color);
    }
}
