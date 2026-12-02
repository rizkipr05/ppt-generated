# AI SOAP Generator

Sistem otomatisasi pengolahan formulir **SOAP** (*Subjective, Objective, Assessment, Planning*) menjadi narasi medis terstruktur untuk kebutuhan **Morning Report** rumah sakit, lengkap dengan ekstraksi dokumen OCR / AI Vision dan ekspor presentasi PowerPoint (`.pptx`) berbasis template resmi rumah sakit.

## Fitur Utama

- **Autentikasi & Role-Based Access Control (Admin & Dokter)**
  - Redirect otomatis sesuai role, middleware status akun aktif, pembatasan kepemilikan data (Dokter hanya melihat/mengelola SOAP miliknya; hanya Dokter pemilik yang dapat menyetujui hasil AI).
- **Dashboard Admin & Manajemen Operasional**
  - Statistik real-time MySQL, grafik aktivitas SOAP 14 hari & penggunaan bulanan, manajemen pengguna (+ reset kata sandi & toggle aktif), data dokter, data pasien, riwayat SOAP rumah sakit, laporan + ekspor CSV, serta pengaturan profil & logo rumah sakit.
- **Dashboard Dokter & Modul Input SOAP (Manual + OCR)**
  - Input manual terstruktur (Identitas Pasien, S, O, A, P, serta lampiran gambar klinis EKG/Rontgen).
  - Upload formulir SOAP (`JPG`, `JPEG`, `PNG`, `PDF`) dengan drag-and-drop, preview dokumen, progress bar, dan ekstraksi otomatis oleh **OCR / AI Vision** yang mengisi form untuk direview dokter terlebih dahulu.
- **AI SOAP Processing & Halaman Review AI**
  - Mendukung OpenAI / OpenAI-compatible, Google Gemini, Anthropic Claude, serta **mode penyusun klinis fallback** apabila API Key belum diisi.
  - Menjaga fakta klinis, tidak mengubah angka vital sign, menandai kolom yang kosong, memisahkan data asli dokter dari narasi AI, serta menyimpan audit trail revisi (`soap_revisions`) dan log pemrosesan (`ai_processing_logs`).
- **PowerPoint Generator (`.pptx`)**
  - Admin dapat mengunggah template resmi rumah sakit (`.pptx`), menganalisis placeholder otomatis, atau langsung menggunakan template polos berlogo RS (sistem mempertahankan tema, slide master, dan logo).
  - Otomatis menyisipkan lampiran gambar klinis dan memecah slide panjang menjadi slide lanjutan (`(Lanjutan)`) dengan auto-fit teks.

---

## Persyaratan Sistem

- PHP **8.3+** (dengan ekstensi `pdo_mysql`, `zip`, `gd`, `dom`, `mbstring`, `curl`, `fileinfo`)
- Composer (tersedia juga `composer.phar` lokal di root proyek: `php composer.phar`)
- MySQL **8.0+**
- Node.js **20+** & npm

---

## Panduan Instalasi

1. **Instal dependensi PHP & Frontend**
   ```bash
   php composer.phar install
   npm install
   npm run build
   ```

2. **Konfigurasi `.env` & Database MySQL**
   Buat database MySQL baru bernama `ai_soap_generator`, lalu sesuaikan `.env`:
   ```env
   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=ai_soap_generator
   DB_USERNAME=root
   DB_PASSWORD=password_mysql_anda
   ```
   Pastikan `APP_KEY` sudah terisi (atau jalankan `php artisan key:generate`).

3. **Jalankan Migrasi & Seeder**
   ```bash
   php artisan migrate --seed
   ```
   Seeder otomatis membuat:
   - Role `admin` dan `dokter`
   - Akun awal Admin & Dokter
   - Pengaturan default sistem
   - Template PowerPoint resmi rumah sakit default (`default-hospital-morning-report.pptx`)
   - Data contoh pasien & SOAP fiktif beserta hasil ekspor `.pptx`

4. **Jalankan Server Aplikasi**
   ```bash
   php artisan serve
   ```
   Buka `http://localhost:8000` di browser.

---

## Akun Awal (Database Seeder)

| Role | Email | Kata Sandi |
| :--- | :--- | :--- |
| **Admin** | `admin@rs-demo.local` | `Admin123!` |
| **Dokter 1** | `dr.andi@rs-demo.local` | `Dokter123!` |
| **Dokter 2** | `dr.rina@rs-demo.local` | `Dokter123!` |

> Segera ubah kata sandi default sebelum digunakan di lingkungan produksi rumah sakit.

---

## Konfigurasi AI & OCR (`.env` atau Panel Admin)

API Key dapat diatur melalui `.env` maupun halaman **Admin → Pengaturan AI & OCR** (disimpan terenkripsi di tabel `system_settings` dan tidak pernah ditampilkan utuh di frontend):

```env
AI_PROVIDER=openai
AI_API_KEY=
AI_API_ENDPOINT=https://api.openai.com/v1/chat/completions
AI_MODEL=gpt-4o-mini

OCR_PROVIDER=ai_vision
OCR_API_KEY=
OCR_API_ENDPOINT=
OCR_MODEL=gpt-4o-mini

AI_FALLBACK_ENABLED=true
SOAP_MAX_UPLOAD_MB=10
```

Jika `AI_API_KEY` / `OCR_API_KEY` kosong dan `AI_FALLBACK_ENABLED=true`, sistem tetap berfungsi menggunakan parser PDF lokal dan penyusun klinis deterministik untuk keperluan pengujian end-to-end.

---

## Placeholder Template PowerPoint Resmi

Jika rumah sakit mengunggah `.pptx` kustom, Anda dapat menempatkan placeholder berikut di dalam kotak teks slide:

`{{hospital_name}}`, `{{report_title}}`, `{{department}}`, `{{doctor_name}}`, `{{exam_date}}`, `{{patient_name}}`, `{{mrn}}`, `{{gender}}`, `{{age}}`, `{{subjective_summary}}`, `{{chief_complaint}}`, `{{hpi}}`, `{{pmh}}`, `{{medications}}`, `{{allergies}}`, `{{vital_signs}}`, `{{physical_exam}}`, `{{supporting_exam}}`, `{{diagnosis}}`, `{{differential_diagnosis}}`, `{{medical_problems}}`, `{{diagnostic_plan}}`, `{{therapy}}`, `{{medication_plan}}`, `{{education}}`, `{{follow_up}}`, `{{morning_report_narrative}}`.

Jika file `.pptx` yang diunggah tidak memakai placeholder di atas, sistem otomatis mempertahankan tema, slide master, dan logo rumah sakit dari template tersebut lalu menyusun 8 slide Morning Report secara otomatis.

---

## Pengujian Otomatis

```bash
php artisan test --testsuite=Unit
```
