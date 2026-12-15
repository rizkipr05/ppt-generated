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
            <form method="POST" action="{{ route('doctor.profile.password') }}" class="space-y-4" x-data="{ password: '', passwordConfirmation: '', showCurrent: false, showPassword: false, showConfirmation: false }">
                @csrf
                @method('PUT')
                <div>
                    <label class="saas-label">Kata Sandi Saat Ini *</label>
                    <div class="relative">
                        <input :type="showCurrent ? 'text' : 'password'" name="current_password" autocomplete="current-password" required class="saas-input pr-24 @error('current_password') border-rose-400 @enderror">
                        <button type="button" @click="showCurrent = !showCurrent"
                                class="absolute right-2 top-1/2 -translate-y-1/2 px-2.5 py-1 text-[11px] font-medium text-slate-600 hover:text-slate-900 bg-slate-100 hover:bg-slate-200 rounded-[6px] transition-colors">
                            <span x-text="showCurrent ? 'Sembunyikan' : 'Lihat'"></span>
                        </button>
                    </div>
                    @error('current_password')
                        <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                    @enderror
                </div>
                <div>
                    <label class="saas-label">Kata Sandi Baru *</label>
                    <div class="relative">
                        <input :type="showPassword ? 'text' : 'password'" name="password" x-model="password" autocomplete="new-password" required minlength="8" class="saas-input pr-24 @error('password') border-rose-400 @enderror">
                        <button type="button" @click="showPassword = !showPassword"
                                class="absolute right-2 top-1/2 -translate-y-1/2 px-2.5 py-1 text-[11px] font-medium text-slate-600 hover:text-slate-900 bg-slate-100 hover:bg-slate-200 rounded-[6px] transition-colors">
                            <span x-text="showPassword ? 'Sembunyikan' : 'Lihat'"></span>
                        </button>
                    </div>
                    @error('password')
                        <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                    @enderror
                </div>
                <div>
                    <label class="saas-label">Konfirmasi Kata Sandi Baru *</label>
                    <div class="relative">
                        <input :type="showConfirmation ? 'text' : 'password'" name="password_confirmation" x-model="passwordConfirmation" autocomplete="new-password" required minlength="8" class="saas-input pr-24" :class="passwordConfirmation.length > 0 && password !== passwordConfirmation ? 'border-rose-400' : ''">
                        <button type="button" @click="showConfirmation = !showConfirmation"
                                class="absolute right-2 top-1/2 -translate-y-1/2 px-2.5 py-1 text-[11px] font-medium text-slate-600 hover:text-slate-900 bg-slate-100 hover:bg-slate-200 rounded-[6px] transition-colors">
                            <span x-text="showConfirmation ? 'Sembunyikan' : 'Lihat'"></span>
                        </button>
                    </div>
                    <p x-cloak x-show="passwordConfirmation.length > 0 && password !== passwordConfirmation" class="mt-1 text-xs text-rose-600">Konfirmasi kata sandi belum cocok.</p>
                    <p x-cloak x-show="passwordConfirmation.length > 0 && password === passwordConfirmation" class="mt-1 text-xs text-emerald-600">Konfirmasi kata sandi cocok.</p>
                </div>
                <button type="submit" class="btn-primary w-full" :disabled="passwordConfirmation.length > 0 && password !== passwordConfirmation">Perbarui Kata Sandi</button>
            </form>
        </x-card>
    </div>
</x-layouts.app>
