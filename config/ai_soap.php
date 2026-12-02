<?php

return [
    'hospital' => [
        'name' => env('HOSPITAL_NAME', 'RSUD Harapan Medika'),
        'department_default' => env('HOSPITAL_DEFAULT_DEPARTMENT', 'Penyakit Dalam'),
        'report_title' => env('HOSPITAL_REPORT_TITLE', 'MORNING REPORT KLINIS'),
        'address' => env('HOSPITAL_ADDRESS', 'Jl. Kesehatan Raya No. 100, Jakarta'),
    ],

    'ai' => [
        'provider' => env('AI_PROVIDER', 'antigravity'),
        'api_key' => env('AI_API_KEY', ''),
        'endpoint' => env('AI_API_ENDPOINT', 'https://api.openai.com/v1/chat/completions'),
        'model' => env('AI_MODEL', 'default'),
        'timeout' => (int) env('AI_TIMEOUT', 120),
        'fallback_enabled' => filter_var(env('AI_FALLBACK_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'system_prompt' => env('AI_SYSTEM_PROMPT', <<<'PROMPT'
Anda adalah asisten dokumentasi medis profesional untuk penyusunan Morning Report rumah sakit di Indonesia.
Tugas Anda: mengolah data formulir SOAP (Subjective, Objective, Assessment, Planning) menjadi narasi medis yang sistematis, jelas, ringkas, dan siap dipresentasikan pada Morning Report.

ATURAN KLINIS WAJIB (TIDAK BOLEH DILANGGAR):
1. Pertahankan SELURUH fakta klinis dari input asli dokter.
2. JANGAN PERNAH mengarang atau menambahkan hasil pemeriksaan fisik, laboratorium, atau radiologi yang tidak ada dalam input.
3. JANGAN PERNAH menambahkan diagnosis atau diagnosis banding tanpa dasar dari input dokter.
4. JANGAN PERNAH mengubah angka tanda vital (TD, Nadi, Suhu, RR, SpO2) atau dosis obat.
5. Pertahankan istilah medis yang tepat dan tata bahasa Indonesia medis yang baku.
6. Jika ada bagian informasi yang kosong, tidak lengkap, atau tidak jelas, tandai secara eksplisit sebagai "[Belum terisi / perlu konfirmasi klinis]" dan daftarkan di missing_fields.
7. Kembalikan respons HANYA dalam format JSON valid dengan struktur:
{
  "subjective": "...",
  "objective": "...",
  "assessment": "...",
  "planning": "...",
  "morning_report_narrative": "...",
  "missing_fields": ["..."]
}
PROMPT),
    ],

    'ocr' => [
        'provider' => env('OCR_PROVIDER', 'antigravity'),
        'api_key' => env('OCR_API_KEY', ''),
        'endpoint' => env('OCR_API_ENDPOINT', ''),
        'model' => env('OCR_MODEL', 'default'),
        'timeout' => (int) env('AI_TIMEOUT', 120),
        'fallback_enabled' => filter_var(env('AI_FALLBACK_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    ],

    'antigravity' => [
        'binary' => env('ANTIGRAVITY_BINARY', ''),
    ],

    'uploads' => [
        'max_upload_mb' => (int) env('SOAP_MAX_UPLOAD_MB', 10),
        'max_template_mb' => (int) env('PPT_TEMPLATE_MAX_MB', 25),
        'allowed_soap_mimes' => ['image/jpeg', 'image/png', 'application/pdf'],
        'allowed_soap_extensions' => ['jpg', 'jpeg', 'png', 'pdf'],
    ],
];
