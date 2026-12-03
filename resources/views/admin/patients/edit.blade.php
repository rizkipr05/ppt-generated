<x-layouts.app title="Edit Data Pasien" subtitle="Perbarui identitas pasien">
    <x-card title="Edit Pasien: {{ $patient->full_name }}">
        <form method="POST" action="{{ route('admin.patients.update', $patient) }}" class="space-y-4">
            @csrf
            @method('PUT')
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="saas-label">Nomor Rekam Medis *</label>
                    <input type="text" name="medical_record_number" value="{{ old('medical_record_number', $patient->medical_record_number) }}" required class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Nama Lengkap Pasien *</label>
                    <input type="text" name="full_name" value="{{ old('full_name', $patient->full_name) }}" required class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Jenis Kelamin *</label>
                    <select name="gender" required class="saas-input">
                        <option value="L" @selected(old('gender', $patient->gender) === 'L')>Laki-laki</option>
                        <option value="P" @selected(old('gender', $patient->gender) === 'P')>Perempuan</option>
                    </select>
                </div>
                <div>
                    <label class="saas-label">Tanggal Lahir</label>
                    <input type="date" name="date_of_birth" value="{{ old('date_of_birth', $patient->date_of_birth?->format('Y-m-d')) }}" class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Umur (Tahun)</label>
                    <input type="number" name="age" value="{{ old('age', $patient->age) }}" min="0" max="130" class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Golongan Darah</label>
                    <select name="blood_type" class="saas-input">
                        <option value="">Tidak diketahui</option>
                        @foreach(['A', 'B', 'AB', 'O'] as $bt)
                            <option value="{{ $bt }}" @selected(old('blood_type', $patient->blood_type) === $bt)>{{ $bt }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="saas-label">Nomor Telepon</label>
                    <input type="text" name="phone" value="{{ old('phone', $patient->phone) }}" class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Agama</label>
                    <input type="text" name="religion" value="{{ old('religion', $patient->religion) }}" class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Pendidikan</label>
                    <input type="text" name="education_level" value="{{ old('education_level', $patient->education_level) }}" class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Pekerjaan</label>
                    <input type="text" name="occupation" value="{{ old('occupation', $patient->occupation) }}" class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Catatan Alergi</label>
                    <input type="text" name="allergies_note" value="{{ old('allergies_note', $patient->allergies_note) }}" class="saas-input">
                </div>
            </div>
            <div>
                <label class="saas-label">Alamat</label>
                <textarea name="address" rows="2" class="saas-input">{{ old('address', $patient->address) }}</textarea>
            </div>
            <div class="pt-3 flex items-center justify-end gap-2 border-t border-[#E2E8F0]">
                <a href="{{ route('admin.patients.index') }}" class="btn-secondary">Kembali</a>
                <button type="submit" class="btn-primary">Simpan Perubahan</button>
            </div>
        </form>
    </x-card>
</x-layouts.app>
