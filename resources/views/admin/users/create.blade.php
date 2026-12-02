<x-layouts.app title="Tambah Pengguna" subtitle="Buat akun Admin atau Dokter baru">
    <x-card title="Formulir Pengguna Baru">
        <form method="POST" action="{{ route('admin.users.store') }}" class="space-y-4" x-data="{ roleId: '{{ old('role_id', $roles->firstWhere('name', 'dokter')?->id) }}' }">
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
                    <input type="password" name="password" required minlength="8" class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Konfirmasi Kata Sandi *</label>
                    <input type="password" name="password_confirmation" required minlength="8" class="saas-input">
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
                <button type="submit" class="btn-primary">Simpan Pengguna</button>
            </div>
        </form>
    </x-card>
</x-layouts.app>
