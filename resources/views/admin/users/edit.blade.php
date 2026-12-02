<x-layouts.app title="Edit Pengguna" subtitle="Perbarui informasi akun dan hak akses">
    <x-card title="Edit Pengguna: {{ $user->name }}">
        <form method="POST" action="{{ route('admin.users.update', $user) }}" class="space-y-4">
            @csrf
            @method('PUT')
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="saas-label">Nama Lengkap *</label>
                    <input type="text" name="name" value="{{ old('name', $user->name) }}" required class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Email *</label>
                    <input type="email" name="email" value="{{ old('email', $user->email) }}" required class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Nomor Telepon</label>
                    <input type="text" name="phone" value="{{ old('phone', $user->phone) }}" class="saas-input">
                </div>
                <div>
                    <label class="saas-label">Role Pengguna *</label>
                    <select name="role_id" required class="saas-input">
                        @foreach($roles as $role)
                            <option value="{{ $role->id }}" @selected(old('role_id', $user->role_id) == $role->id)>{{ $role->display_name }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $user->is_active)) class="rounded border-slate-300 text-[#2563EB]">
                <span>Akun Aktif</span>
            </label>

            <div class="pt-3 flex items-center justify-end gap-2 border-t border-[#E2E8F0]">
                <a href="{{ route('admin.users.index') }}" class="btn-secondary">Kembali</a>
                <button type="submit" class="btn-primary">Simpan Perubahan</button>
            </div>
        </form>
    </x-card>
</x-layouts.app>
