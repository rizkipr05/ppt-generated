<x-layouts.app title="Profil Saya" subtitle="Kelola informasi dokter dan keamanan akun">
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <x-card title="Informasi Profil Dokter" class="lg:col-span-2">
            <form method="POST" action="{{ route('doctor.profile.update') }}" class="space-y-4">
                @csrf
                @method('PUT')
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="saas-label">Gelar Depan</label>
                        <input type="text" name="title_prefix" value="{{ old('title_prefix', $doctor?->title_prefix) }}" class="saas-input">
                    </div>
                    <div>
                        <label class="saas-label">Nama Lengkap *</label>
                        <input type="text" name="name" value="{{ old('name', $user->name) }}" required class="saas-input">
                    </div>
                    <div>
                        <label class="saas-label">Gelar Belakang</label>
                        <input type="text" name="title_suffix" value="{{ old('title_suffix', $doctor?->title_suffix) }}" class="saas-input">
                    </div>
                    <div>
                        <label class="saas-label">Email *</label>
                        <input type="email" name="email" value="{{ old('email', $user->email) }}" required class="saas-input">
                    </div>
                    <div>
                        <label class="saas-label">Spesialisasi *</label>
                        <input type="text" name="specialization" value="{{ old('specialization', $doctor?->specialization) }}" required class="saas-input">
                    </div>
                    <div>
                        <label class="saas-label">Departemen / Unit *</label>
                        <input type="text" name="department" value="{{ old('department', $doctor?->department) }}" required class="saas-input">
                    </div>
                    <div>
                        <label class="saas-label">NIP</label>
                        <input type="text" name="nip" value="{{ old('nip', $doctor?->nip) }}" class="saas-input">
                    </div>
                    <div>
                        <label class="saas-label">Nomor Telepon</label>
                        <input type="text" name="phone" value="{{ old('phone', $user->phone) }}" class="saas-input">
                    </div>
                    <div>
                        <label class="saas-label">Nomor STR</label>
                        <input type="text" name="str_number" value="{{ old('str_number', $doctor?->str_number) }}" class="saas-input">
                    </div>
                    <div>
                        <label class="saas-label">Nomor SIP</label>
                        <input type="text" name="sip_number" value="{{ old('sip_number', $doctor?->sip_number) }}" class="saas-input">
                    </div>
                </div>
                <div class="pt-3 flex justify-end border-t border-[#E2E8F0]">
                    <button type="submit" class="btn-primary">Simpan Profil</button>
                </div>
            </form>
        </x-card>

        <x-card title="Ubah Kata Sandi">
            <form method="POST" action="{{ route('doctor.profile.password') }}" class="space-y-4">
                @csrf
                @method('PUT')
                <div>
                    <label class="saas-label">Kata Sandi Saat Ini *</label>
                    <input type="password" name="current_password" required class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Kata Sandi Baru *</label>
                    <input type="password" name="password" required minlength="8" class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Konfirmasi Kata Sandi Baru *</label>
                    <input type="password" name="password_confirmation" required minlength="8" class="saas-input">
                </div>
                <button type="submit" class="btn-primary w-full">Perbarui Kata Sandi</button>
            </form>
        </x-card>
    </div>
</x-layouts.app>
