<x-layouts.app title="Tambah Pengguna" subtitle="Buat akun Admin atau Dokter baru">
    <x-card title="Formulir Pengguna Baru">
        <form method="POST" action="{{ route('admin.users.store') }}" class="space-y-4" x-data="{ roleId: '{{ old('role_id', $roles->firstWhere('name', 'dokter')?->id) }}', password: '', passwordConfirmation: '', showPassword: false, showPasswordConfirmation: false }">
            @csrf
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="saas-label">Nama Lengkap *</label>
                    <input type="text" name="name" value="{{ old('name') }}" required class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Email *</label>
                    <input type="email" name="email" value="{{ old('email') }}" required class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Nomor Telepon</label>
                    <input type="text" name="phone" value="{{ old('phone') }}" class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Role Pengguna *</label>
                    <select name="role_id" x-model="roleId" required class="saas-input">
                        @foreach($roles as $role)
                            <option value="{{ $role->id }}">{{ $role->display_name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="saas-label">Kata Sandi *</label>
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
                    <label class="saas-label">Konfirmasi Kata Sandi *</label>
                    <div class="relative">
                        <input :type="showPasswordConfirmation ? 'text' : 'password'" name="password_confirmation" x-model="passwordConfirmation" autocomplete="new-password" required minlength="8" class="saas-input pr-24" :class="passwordConfirmation.length > 0 && password !== passwordConfirmation ? 'border-rose-400' : ''">
                        <button type="button" @click="showPasswordConfirmation = !showPasswordConfirmation"
                                class="absolute right-2 top-1/2 -translate-y-1/2 px-2.5 py-1 text-[11px] font-medium text-slate-600 hover:text-slate-900 bg-slate-100 hover:bg-slate-200 rounded-[6px] transition-colors">
                            <span x-text="showPasswordConfirmation ? 'Sembunyikan' : 'Lihat'"></span>
                        </button>
                    </div>
                    <p x-cloak x-show="passwordConfirmation.length > 0 && password !== passwordConfirmation" class="mt-1 text-xs text-rose-600">Konfirmasi kata sandi belum cocok.</p>
                    <p x-cloak x-show="passwordConfirmation.length > 0 && password === passwordConfirmation" class="mt-1 text-xs text-emerald-600">Konfirmasi kata sandi cocok.</p>
                </div>
            </div>

            @php $dokterRoleId = $roles->firstWhere('name', 'dokter')?->id; @endphp
            <div x-show="roleId == '{{ $dokterRoleId }}'" class="p-4 rounded-[10px] bg-[#F8FAFC] border border-[#E2E8F0] space-y-3">
                <p class="text-xs font-bold text-slate-700 uppercase tracking-wide">Profil Dokter</p>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="saas-label">Gelar Depan</label>
                        <input type="text" name="title_prefix" value="{{ old('title_prefix', 'dr.') }}" class="saas-input">
                    </div>
                    <div>
                        <label class="saas-label">Gelar Belakang</label>
                        <input type="text" name="title_suffix" value="{{ old('title_suffix') }}" placeholder="Sp.PD" class="saas-input">
                    </div>
                    <div>
                        <label class="saas-label">Spesialisasi</label>
                        <input type="text" name="specialization" value="{{ old('specialization', 'Penyakit Dalam') }}" class="saas-input">
                    </div>
                    <div>
                        <label class="saas-label">Departemen / Unit</label>
                        <input type="text" name="department" value="{{ old('department', 'Penyakit Dalam') }}" class="saas-input">
                    </div>
                </div>
            </div>

            <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                <input type="checkbox" name="is_active" value="1" checked class="rounded border-slate-300 text-[#2563EB]">
                <span>Akun langsung aktif</span>
            </label>

            <div class="pt-3 flex items-center justify-end gap-2 border-t border-[#E2E8F0]">
                <a href="{{ route('admin.users.index') }}" class="btn-secondary">Batal</a>
                <button type="submit" class="btn-primary" :disabled="passwordConfirmation.length > 0 && password !== passwordConfirmation">Simpan Pengguna</button>
            </div>
        </form>
    </x-card>
</x-layouts.app>
