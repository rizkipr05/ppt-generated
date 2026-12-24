<script>
window.WhoGrowthEngine = (function () {
    function computeZ(x, l, m, s) {
        if (!x || x <= 0 || !m || m <= 0 || !s || s <= 0) return null;
        if (Math.abs(l) < 1e-9) {
            return Math.log(x / m) / s;
        }
        let z = (Math.pow(x / m, l) - 1) / (l * s);
        if (z > 3.0) {
            const sd3 = m * Math.pow(1 + l * s * 3, 1 / l);
            const sd2 = m * Math.pow(1 + l * s * 2, 1 / l);
            if (sd3 > sd2) z = 3 + (x - sd3) / (sd3 - sd2);
        } else if (z < -3.0) {
            const sd3 = m * Math.pow(1 + l * s * -3, 1 / l);
            const sd2 = m * Math.pow(1 + l * s * -2, 1 / l);
            if (sd2 > sd3) z = -3 + (x - sd3) / (sd2 - sd3);
        }
        return z;
    }

    function valueAtZ(z, l, m, s) {
        if (Math.abs(l) < 1e-9) return m * Math.exp(s * z);
        const inner = 1 + l * s * z;
        if (inner <= 0) return m;
        return m * Math.pow(inner, 1 / l);
    }

    function lookupLms(table, keyVal) {
        if (!table) return null;
        const keys = Object.keys(table).map(Number).sort((a, b) => a - b);
        if (keys.length === 0) return null;
        if (keyVal < keys[0] - 0.5 || keyVal > keys[keys.length - 1] + 0.5) return null;
        const clamped = Math.max(keys[0], Math.min(keys[keys.length - 1], keyVal));
        const fmt = (n) => Number.isInteger(n) ? String(n) : (table[n.toFixed(1)] ? n.toFixed(1) : String(n));

        let lo = 0, hi = keys.length - 1;
        while (lo <= hi) {
            const mid = (lo + hi) >> 1;
            if (Math.abs(keys[mid] - clamped) < 1e-6) {
                return table[fmt(keys[mid])] || table[String(keys[mid])] || null;
            }
            if (keys[mid] < clamped) lo = mid + 1;
            else hi = mid - 1;
        }
        const upper = Math.min(keys.length - 1, Math.max(0, lo));
        const lower = Math.max(0, upper - 1);
        const k1 = keys[lower], k2 = keys[upper];
        const v1 = table[fmt(k1)] || table[String(k1)];
        const v2 = table[fmt(k2)] || table[String(k2)];
        if (!v1 || !v2 || Math.abs(k2 - k1) < 1e-9) return v1 || v2 || null;
        const t = (clamped - k1) / (k2 - k1);
        return [
            v1[0] + t * (v2[0] - v1[0]),
            v1[1] + t * (v2[1] - v1[1]),
            v1[2] + t * (v2[2] - v1[2]),
        ];
    }

    function classifyBbU(z) {
        if (z < -3) return { range: 'Z < -3 SD', status: 'Berat Badan Sangat Kurang' };
        if (z < -2) return { range: '-3 SD ≤ Z < -2 SD', status: 'Berat Badan Kurang' };
        if (z <= 1) return { range: '-2 SD < Z < + 2 SD', status: 'Normal' };
        if (z <= 2) return { range: '+1 SD < Z ≤ +2 SD', status: 'Risiko Berat Badan Lebih' };
        return { range: 'Z > +2 SD', status: 'Risiko Berat Badan Lebih' };
    }

    function classifyPbU(z) {
        if (z < -3) return { range: 'Z < -3 SD', status: 'Sangat Pendek (Severely Stunted)' };
        if (z < -2) return { range: '-3 SD ≤ Z < -2 SD', status: 'Pendek (Stunted)' };
        if (z <= 2) return { range: '-2 SD < Z < + 2 SD', status: 'Normal' };
        if (z <= 3) return { range: '+2 SD < Z ≤ +3 SD', status: 'Tinggi' };
        return { range: 'Z > +3 SD', status: 'Tinggi' };
    }

    function classifyBbPb(z) {
        if (z < -3) return { range: 'Z < -3 SD', status: 'Gizi Buruk' };
        if (z < -2) return { range: '-3 SD ≤ Z < -2 SD', status: 'Gizi Kurang' };
        if (z <= 1) return { range: '-2 SD < Z < + 2 SD', status: 'Gizi Baik' };
        if (z <= 2) return { range: '+1 SD < Z ≤ +2 SD', status: 'Berisiko Gizi Lebih' };
        if (z <= 3) return { range: '+2 SD < Z ≤ +3 SD', status: 'Gizi Lebih' };
        return { range: 'Z > +3 SD', status: 'Obesitas' };
    }

    function calculate(lmsData, gender, years, months, days, weightKg, heightCm) {
        const sex = ['P', 'F', 'PEREMPUAN', '2'].includes(String(gender || 'L').toUpperCase()) ? '2' : '1';
        const totalDays = Math.max(0, Math.round((years * 365.25) + (months * 30.4375) + days));
        const ageMonths = totalDays / 30.4375;

        let bbU = { indicator: 'BB/U', z: null, range: '-', status: 'Isi BB & usia' };
        if (weightKg > 0) {
            const tbl = totalDays <= 1856 ? lmsData?.wfa_0_5_m?.[sex] : (ageMonths <= 120 ? lmsData?.wfa_5_10?.[sex] : null);
            const lms = tbl ? lookupLms(tbl, ageMonths) : null;
            if (lms) {
                const z = computeZ(weightKg, lms[0], lms[1], lms[2]);
                bbU = { indicator: 'BB/U', z: Number(z.toFixed(2)), ...classifyBbU(z) };
            } else if (ageMonths > 120) {
                bbU = { indicator: 'BB/U', z: null, range: 'Usia > 10 thn', status: 'Gunakan IMT/U' };
            }
        }

        const pbLabel = ageMonths < 24 ? 'PB/U' : 'TB/U';
        let pbU = { indicator: pbLabel, z: null, range: '-', status: 'Isi PB/TB & usia' };
        if (heightCm > 0) {
            const tbl = totalDays <= 1856 ? lmsData?.lhfa_0_5_m?.[sex] : (ageMonths <= 228 ? lmsData?.hfa_5_19?.[sex] : null);
            const lms = tbl ? lookupLms(tbl, ageMonths) : null;
            if (lms) {
                const z = computeZ(heightCm, lms[0], lms[1], lms[2]);
                pbU = { indicator: pbLabel, z: Number(z.toFixed(2)), ...classifyPbU(z) };
            }
        }

        const bbPbLabel = totalDays > 1856 ? 'IMT/U' : (ageMonths < 24 ? 'BB/PB' : 'BB/TB');
        let bbPb = { indicator: bbPbLabel, z: null, range: '-', status: 'Isi BB & PB/TB' };
        if (weightKg > 0 && heightCm > 0) {
            if (totalDays <= 1856) {
                const tbl = ageMonths < 24 ? lmsData?.wfl_0_2?.[sex] : lmsData?.wfh_2_5?.[sex];
                const lms = tbl ? lookupLms(tbl, heightCm) : null;
                if (lms) {
                    const z = computeZ(weightKg, lms[0], lms[1], lms[2]);
                    bbPb = { indicator: bbPbLabel, z: Number(z.toFixed(2)), ...classifyBbPb(z) };
                } else {
                    bbPb = { indicator: bbPbLabel, z: null, range: 'PB/TB di luar rentang WHO', status: '-' };
                }
            } else if (ageMonths <= 228) {
                const bmi = weightKg / Math.pow(heightCm / 100, 2);
                const lms = lookupLms(lmsData?.bfa_5_19?.[sex], ageMonths);
                if (lms) {
                    const z = computeZ(bmi, lms[0], lms[1], lms[2]);
                    bbPb = { indicator: 'IMT/U', z: Number(z.toFixed(2)), ...classifyBbPb(z) };
                }
            }
        }

        return { sex, ageMonths, totalDays, bbU, pbU, bbPb };
    }

    function drawChart(canvas, lmsData, kind, sex, ageMonths, weightKg, heightCm) {
        if (!canvas || !lmsData) return;
        const ctx = canvas.getContext('2d');
        const W = canvas.width;
        const H = canvas.height;
        ctx.clearRect(0, 0, W, H);
        ctx.fillStyle = '#FFFFFF';
        ctx.fillRect(0, 0, W, H);

        const sexLabel = sex === '2' ? 'GIRLS' : 'BOYS';
        const themeColor = sex === '2' ? '#C84B88' : '#1875A6';
        const titleColor = sex === '2' ? '#BE3C80' : '#2278AC';

        let spec;
        if (kind === 'bb_u') {
            if (ageMonths <= 24) {
                spec = {
                    title: `Weight-for-age ${sexLabel}`, subtitle: 'Birth to 2 years (z-scores)',
                    xMin: 0, xMax: 24, yMin: 2, yMax: 17.6, yTickMax: 17, yMajor: 1, yMinor: 0.2,
                    yTitle: 'Weight (kg)', xTitle: 'Age (completed months and years)',
                    zLines: [3, 2, 0, -2, -3], table: lmsData.wfa_0_5_m?.[sex], ptX: ageMonths, ptY: weightKg,
                    ticks: Array.from({ length: 25 }, (_, m) => ({ val: m, label: m === 0 ? 'Birth' : (m === 12 ? '1 year' : (m === 24 ? '2 years' : String(m % 12))), major: m % 12 === 0 })),
                };
            } else if (ageMonths <= 60) {
                spec = {
                    title: `Weight-for-age ${sexLabel}`, subtitle: '2 to 5 years (z-scores)',
                    xMin: 24, xMax: 60, yMin: 8, yMax: 28, yTickMax: 28, yMajor: 2, yMinor: 0.5,
                    yTitle: 'Weight (kg)', xTitle: 'Age (completed months and years)',
                    zLines: [3, 2, 0, -2, -3], table: lmsData.wfa_0_5_m?.[sex], ptX: ageMonths, ptY: weightKg,
                    ticks: Array.from({ length: 19 }, (_, idx) => { const m = 24 + idx * 2; return { val: m, label: m % 12 === 0 ? `${m/12}y` : String(m % 12), major: m % 12 === 0 }; }),
                };
            } else {
                spec = {
                    title: `Weight-for-age ${sexLabel}`, subtitle: '5 to 10 years (z-scores)',
                    xMin: 60, xMax: 120, yMin: 12, yMax: 52, yTickMax: 52, yMajor: 4, yMinor: 1,
                    yTitle: 'Weight (kg)', xTitle: 'Age (completed years)',
                    zLines: [3, 2, 0, -2, -3], table: lmsData.wfa_5_10?.[sex], ptX: Math.min(120, ageMonths), ptY: weightKg,
                    ticks: [60, 72, 84, 96, 108, 120].map((m) => ({ val: m, label: String(m / 12), major: true })),
                };
            }
        } else if (kind === 'pb_u') {
            if (ageMonths <= 24) {
                spec = {
                    title: `Length-for-age ${sexLabel}`, subtitle: 'Birth to 2 years (z-scores)',
                    xMin: 0, xMax: 24, yMin: 45, yMax: 97.5, yTickMax: 95, yMajor: 5, yMinor: 1,
                    yTitle: 'Length (cm)', xTitle: 'Age (completed months and years)',
                    zLines: [3, 2, 0, -2, -3], table: lmsData.lhfa_0_5_m?.[sex], ptX: ageMonths, ptY: heightCm,
                    ticks: Array.from({ length: 25 }, (_, m) => ({ val: m, label: m === 0 ? 'Birth' : (m === 12 ? '1 year' : (m === 24 ? '2 years' : String(m % 12))), major: m % 12 === 0 })),
                };
            } else if (ageMonths <= 60) {
                spec = {
                    title: `Height-for-age ${sexLabel}`, subtitle: '2 to 5 years (z-scores)',
                    xMin: 24, xMax: 60, yMin: 75, yMax: 125, yTickMax: 125, yMajor: 5, yMinor: 1,
                    yTitle: 'Height (cm)', xTitle: 'Age (completed months and years)',
                    zLines: [3, 2, 0, -2, -3], table: lmsData.lhfa_0_5_m?.[sex], ptX: ageMonths, ptY: heightCm,
                    ticks: Array.from({ length: 19 }, (_, idx) => { const m = 24 + idx * 2; return { val: m, label: m % 12 === 0 ? `${m/12}y` : String(m % 12), major: m % 12 === 0 }; }),
                };
            } else {
                spec = {
                    title: `Height-for-age ${sexLabel}`, subtitle: '5 to 19 years (z-scores)',
                    xMin: 60, xMax: 228, yMin: 95, yMax: 195, yTickMax: 195, yMajor: 10, yMinor: 2,
                    yTitle: 'Height (cm)', xTitle: 'Age (completed years)',
                    zLines: [3, 2, 0, -2, -3], table: lmsData.hfa_5_19?.[sex], ptX: Math.min(228, ageMonths), ptY: heightCm,
                    ticks: Array.from({ length: 15 }, (_, i) => { const y = 5 + i; return { val: y * 12, label: String(y), major: true }; }),
                };
            }
        } else {
            if (ageMonths < 24) {
                spec = {
                    title: `Weight-for-length ${sexLabel}`, subtitle: 'Birth to 2 years (z-scores)',
                    xMin: 45, xMax: 110, yMin: 2, yMax: 24.5, yTickMax: 24, yMajor: 2, yMinor: 0.5,
                    yTitle: 'Weight (kg)', xTitle: 'Length (cm)',
                    zLines: [3, 2, 1, 0, -1, -2, -3], table: lmsData.wfl_0_2?.[sex], ptX: heightCm, ptY: weightKg,
                    ticks: Array.from({ length: 14 }, (_, i) => { const c = 45 + i * 5; return { val: c, label: String(c), major: false }; }),
                };
            } else if (ageMonths <= 60) {
                spec = {
                    title: `Weight-for-height ${sexLabel}`, subtitle: '2 to 5 years (z-scores)',
                    xMin: 65, xMax: 120, yMin: 6, yMax: 30, yTickMax: 30, yMajor: 2, yMinor: 0.5,
                    yTitle: 'Weight (kg)', xTitle: 'Height (cm)',
                    zLines: [3, 2, 1, 0, -1, -2, -3], table: lmsData.wfh_2_5?.[sex], ptX: heightCm, ptY: weightKg,
                    ticks: Array.from({ length: 12 }, (_, i) => { const c = 65 + i * 5; return { val: c, label: String(c), major: false }; }),
                };
            } else {
                const bmi = (weightKg > 0 && heightCm > 0) ? weightKg / Math.pow(heightCm / 100, 2) : null;
                spec = {
                    title: `BMI-for-age ${sexLabel}`, subtitle: '5 to 19 years (z-scores)',
                    xMin: 60, xMax: 228, yMin: 11, yMax: 33, yTickMax: 33, yMajor: 2, yMinor: 0.5,
                    yTitle: 'BMI (kg/m²)', xTitle: 'Age (completed years)',
                    zLines: [3, 2, 1, 0, -1, -2, -3], table: lmsData.bfa_5_19?.[sex], ptX: Math.min(228, ageMonths), ptY: bmi,
                    ticks: Array.from({ length: 15 }, (_, i) => { const y = 5 + i; return { val: y * 12, label: String(y), major: true }; }),
                };
            }
        }

        // Header
        ctx.fillStyle = titleColor;
        ctx.font = 'bold 18px sans-serif';
        ctx.fillText(spec.title, 44, 24);
        ctx.strokeStyle = titleColor;
        ctx.lineWidth = 1;
        ctx.beginPath();
        ctx.moveTo(6, 30);
        ctx.lineTo(250, 30);
        ctx.stroke();

        ctx.fillStyle = '#111827';
        ctx.font = '10px sans-serif';
        ctx.fillText(spec.subtitle, 44, 42);
        ctx.textAlign = 'right';
        ctx.font = 'bold 9px sans-serif';
        ctx.fillText('World Health Organization', W - 16, 28);
        ctx.textAlign = 'left';

        const fX = 16, fY = 50, fW = W - 32, fH = H - 64;
        ctx.fillStyle = themeColor;
        ctx.fillRect(fX, fY, fW, fH);

        const pX = fX + 44, pY = fY + 12, pW = fW - 72, pH = fH - 36;
        ctx.fillStyle = '#FFFFFF';
        ctx.fillRect(pX, pY, pW, pH);

        const mapX = (x) => pX + ((x - spec.xMin) / (spec.xMax - spec.xMin)) * pW;
        const mapY = (y) => pY + pH - ((y - spec.yMin) / (spec.yMax - spec.yMin)) * pH;

        // Horizontal minor + major gridlines
        ctx.lineWidth = 0.5;
        ctx.strokeStyle = '#E2E8F0';
        for (let y = spec.yMin; y <= spec.yMax + 1e-6; y += spec.yMinor) {
            const py = mapY(y);
            ctx.beginPath(); ctx.moveTo(pX, py); ctx.lineTo(pX + pW, py); ctx.stroke();
        }
        ctx.fillStyle = '#FFFFFF';
        ctx.font = 'bold 8px sans-serif';
        for (let y = spec.yMin; y <= spec.yTickMax + 1e-6; y += spec.yMajor) {
            const py = mapY(y);
            ctx.strokeStyle = '#94A3B8';
            ctx.lineWidth = 0.8;
            ctx.beginPath(); ctx.moveTo(pX, py); ctx.lineTo(pX + pW, py); ctx.stroke();
            const lbl = String(Math.round(y));
            ctx.textAlign = 'right';
            ctx.fillText(lbl, pX - 5, py + 3);
            ctx.textAlign = 'left';
            ctx.fillText(lbl, pX + pW + 5, py + 3);
        }

        // Vertical gridlines & ticks
        for (const tk of spec.ticks) {
            const px = mapX(tk.val);
            ctx.strokeStyle = tk.major ? '#475569' : '#CBD5E1';
            ctx.lineWidth = tk.major ? 1.2 : 0.7;
            ctx.beginPath(); ctx.moveTo(px, pY); ctx.lineTo(px, pY + pH); ctx.stroke();
            ctx.fillStyle = '#FFFFFF';
            ctx.textAlign = 'center';
            ctx.font = tk.major ? 'bold 8px sans-serif' : '7px sans-serif';
            ctx.fillText(tk.label, px, pY + pH + (tk.major ? 16 : 9));
        }
        ctx.textAlign = 'center';
        ctx.font = 'bold 9px sans-serif';
        ctx.fillText(spec.xTitle, pX + pW / 2, fY + fH - 6);

        ctx.save();
        ctx.translate(fX + 14, pY + pH / 2);
        ctx.rotate(-Math.PI / 2);
        ctx.fillText(spec.yTitle, 0, 0);
        ctx.restore();
        ctx.textAlign = 'left';

        // Curves
        const curveXMax = spec.xMax - (spec.xMax - spec.xMin) * 0.025;
        for (const zVal of spec.zLines) {
            const clr = (zVal === 3 || zVal === -3) ? '#0F172A' : ((zVal === 2 || zVal === -2) ? '#9B2C2C' : ((zVal === 1 || zVal === -1) ? '#B76E2A' : '#2E7D32'));
            ctx.strokeStyle = clr;
            ctx.lineWidth = zVal === 0 ? 1.8 : 1.2;
            ctx.beginPath();
            let started = false;
            let lastPt = null;
            for (let i = 0; i <= 80; i++) {
                const xv = spec.xMin + (curveXMax - spec.xMin) * (i / 80);
                const lms = lookupLms(spec.table, xv);
                if (!lms) continue;
                const yv = valueAtZ(zVal, lms[0], lms[1], lms[2]);
                if (yv < spec.yMin || yv > spec.yMax) continue;
                const px = mapX(xv), py = mapY(yv);
                if (!started) { ctx.moveTo(px, py); started = true; } else { ctx.lineTo(px, py); }
                lastPt = [px, py];
            }
            ctx.stroke();
            if (lastPt) {
                ctx.fillStyle = clr;
                ctx.font = 'bold 8px sans-serif';
                ctx.fillText(String(zVal), lastPt[0] + 3, lastPt[1] + 3);
            }
        }

        ctx.strokeStyle = '#0F172A';
        ctx.lineWidth = 1;
        ctx.strokeRect(pX, pY, pW, pH);

        if (spec.ptX !== null && spec.ptX !== undefined && spec.ptY !== null && spec.ptY > 0) {
            const dx = mapX(Math.max(spec.xMin, Math.min(spec.xMax, spec.ptX)));
            const dy = mapY(Math.max(spec.yMin, Math.min(spec.yMax, spec.ptY)));
            ctx.beginPath();
            ctx.arc(dx, dy, 5.5, 0, Math.PI * 2);
            ctx.fillStyle = '#EF4444';
            ctx.fill();
            ctx.lineWidth = 1.5;
            ctx.strokeStyle = '#7F1D1D';
            ctx.stroke();
        }
    }

    return { calculate, drawChart };
})();
</script>
