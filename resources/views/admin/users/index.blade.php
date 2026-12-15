<x-layouts.app title="Manajemen Pengguna" subtitle="Kelola akun Administrator dan Dokter">
    <div x-data="{ resetModalOpen: false, resetUrl: '', resetName: '', newPassword: '', newPasswordConfirmation: '', showNewPassword: false, showNewPasswordConfirmation: false }">
        <x-card>
            <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 mb-5">
                <form method="GET" action="{{ route('admin.users.index') }}" class="flex flex-wrap items-center gap-2.5 flex-1">
                    <input type="text" name="search" value="{{ $search }}" placeholder="Cari nama, email, atau telepon..."
                           class="saas-input max-w-xs">

                    <select name="role_id" class="saas-input w-auto">
                        <option value="">Semua Role</option>
                        @foreach($roles as $role)
                            <option value="{{ $role->id }}" @selected($roleFilter == $role->id)>{{ $role->display_name }}</option>
                        @endforeach
                    </select>

                    <select name="status" class="saas-input w-auto">
                        <option value="">Semua Status</option>
                        <option value="active" @selected($statusFilter === 'active')>Aktif</option>
                        <option value="inactive" @selected($statusFilter === 'inactive')>Nonaktif</option>
                    </select>

                    <button type="submit" class="btn-secondary">
                        <i data-lucide="search" class="w-4 h-4"></i> Filter
                    </button>
                    @if($search || $roleFilter || $statusFilter)
                        <a href="{{ route('admin.users.index') }}" class="text-xs text-slate-500 hover:text-slate-700 px-2">Reset</a>
                    @endif
                </form>

                <a href="{{ route('admin.users.create') }}" class="btn-primary shrink-0">
                    <i data-lucide="user-plus" class="w-4 h-4"></i> Tambah Pengguna
                </a>
            </div>

            @if($users->isEmpty())
                <x-empty-state icon="users" title="Tidak ada pengguna ditemukan" description="Coba ubah kata kunci pencarian atau tambahkan pengguna baru." />
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm text-left">
                        <thead class="text-xs uppercase text-slate-500 bg-[#F8FAFC] border-y border-[#E2E8F0]">
                            <tr>
                                @php
                                    $nextDir = $direction === 'asc' ? 'desc' : 'asc';
                                @endphp
                                <th class="px-4 py-3">
                                    <a href="{{ request()->fullUrlWithQuery(['sort' => 'name', 'direction' => $sort === 'name' ? $nextDir : 'asc']) }}" class="inline-flex items-center gap-1 hover:text-[#2563EB]">
                                        Nama <i data-lucide="arrow-up-down" class="w-3 h-3"></i>
                                    </a>
                                </th>
                                <th class="px-4 py-3">
                                    <a href="{{ request()->fullUrlWithQuery(['sort' => 'email', 'direction' => $sort === 'email' ? $nextDir : 'asc']) }}" class="inline-flex items-center gap-1 hover:text-[#2563EB]">
                                        Email <i data-lucide="arrow-up-down" class="w-3 h-3"></i>
                                    </a>
                                </th>
                                <th class="px-4 py-3">Role</th>
                                <th class="px-4 py-3">Status</th>
                                <th class="px-4 py-3">
                                    <a href="{{ request()->fullUrlWithQuery(['sort' => 'last_login_at', 'direction' => $sort === 'last_login_at' ? $nextDir : 'desc']) }}" class="inline-flex items-center gap-1 hover:text-[#2563EB]">
                                        Login Terakhir <i data-lucide="arrow-up-down" class="w-3 h-3"></i>
                                    </a>
                                </th>
                                <th class="px-4 py-3 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-[#E2E8F0]">
                            @foreach($users as $item)
                                <tr class="hover:bg-slate-50/70">
                                    <td class="px-4 py-3 font-medium text-[#1E293B]">
                                        {{ $item->name }}
                                        @if($item->phone)
                                            <p class="text-xs text-slate-400 font-normal">{{ $item->phone }}</p>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-slate-600">{{ $item->email }}</td>
                                    <td class="px-4 py-3">
                                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-slate-100 text-slate-700">
                                            {{ $item->role?->display_name }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3">
                                        <x-status-badge :status="$item->is_active ? 'active' : 'inactive'" />
                                    </td>
                                    <td class="px-4 py-3 text-xs text-slate-500">
                                        {{ $item->last_login_at?->translatedFormat('d M Y H:i') ?? 'Belum pernah' }}
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="flex items-center justify-end gap-1.5">
                                            <a href="{{ route('admin.users.edit', $item) }}" class="btn-secondary py-1.5 px-2.5 text-xs">Edit</a>

                                            <button type="button"
                                                    @click="resetModalOpen = true; resetUrl = '{{ route('admin.users.reset-password', $item) }}'; resetName = '{{ addslashes($item->name) }}'; newPassword = ''; newPasswordConfirmation = ''; showNewPassword = false; showNewPasswordConfirmation = false;"
                                                    class="btn-secondary py-1.5 px-2.5 text-xs">
                                                Reset PW
                                            </button>

                                            @if($item->id !== auth()->id())
                                                <form method="POST" action="{{ route('admin.users.toggle-status', $item) }}">
                                                    @csrf
                                                    @method('PATCH')
                                                    <button type="submit" class="btn-secondary py-1.5 px-2.5 text-xs">
                                                        {{ $item->is_active ? 'Nonaktifkan' : 'Aktifkan' }}
                                                    </button>
                                                </form>

                                                <form method="POST" action="{{ route('admin.users.destroy', $item) }}"
                                                      data-confirm-title="Hapus Pengguna?"
                                                      data-confirm-message="Akun {{ $item->name }} ({{ $item->email }}) akan dihapus dari sistem."
                                                      data-confirm-button="Ya, Hapus"
                                                      data-confirm-variant="danger">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="btn-icon-danger" title="Hapus">
                                                        <i data-lucide="trash-2" class="w-4 h-4"></i>
                                                    </button>
                                                </form>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="mt-4">{{ $users->links() }}</div>
            @endif
        </x-card>

        {{-- Reset Password Modal --}}
        <div x-show="resetModalOpen" x-cloak
             @keydown.escape.window="resetModalOpen = false"
             x-transition:enter="transition ease-out duration-200"
             x-transition:enter-start="opacity-0"
             x-transition:enter-end="opacity-100"
             x-transition:leave="transition ease-in duration-150"
             x-transition:leave-start="opacity-100"
             x-transition:leave-end="opacity-0"
             class="fixed inset-0 z-50 flex items-center justify-center saas-modal-backdrop p-4"
             role="dialog"
             aria-modal="true">
            <div x-show="resetModalOpen"
                 @click.away="resetModalOpen = false"
                 x-transition:enter="transition ease-out duration-200"
                 x-transition:enter-start="opacity-0 scale-95 translate-y-2"
                 x-transition:enter-end="opacity-100 scale-100 translate-y-0"
                 x-transition:leave="transition ease-in duration-150"
                 x-transition:leave-start="opacity-100 scale-100 translate-y-0"
                 x-transition:leave-end="opacity-0 scale-95 translate-y-2"
                 class="saas-modal-panel w-full max-w-md overflow-hidden">
                <form :action="resetUrl" method="POST">
                    @csrf
                    <div class="p-6 space-y-4">
                        <div class="flex items-start justify-between gap-3">
                            <div class="flex items-center gap-3">
                                <span class="w-10 h-10 rounded-[12px] bg-blue-50 border border-blue-200 text-[#2563EB] flex items-center justify-center shrink-0">
                                    <i data-lucide="key-round" class="w-5 h-5"></i>
                                </span>
                                <div>
                                    <h3 class="text-base font-bold text-[#1E293B]">Reset Kata Sandi</h3>
                                    <p class="text-xs text-slate-500 mt-0.5">Untuk akun <strong class="text-slate-700" x-text="resetName"></strong></p>
                                </div>
                            </div>
                            <button type="button" @click="resetModalOpen = false"
                                    class="p-1.5 rounded-[8px] text-slate-400 hover:text-slate-600 hover:bg-slate-100 cursor-pointer transition-colors"
                                    aria-label="Tutup dialog">
                                <i data-lucide="x" class="w-4 h-4"></i>
                            </button>
                        </div>

                        <div class="space-y-3 pt-1">
                            <div>
                                <label class="saas-label">Kata Sandi Baru (min. 8 karakter)</label>
                                <div class="relative">
                                    <input :type="showNewPassword ? 'text' : 'password'" name="new_password" x-model="newPassword" autocomplete="new-password" required minlength="8" class="saas-input pr-24 @error('new_password') border-rose-400 @enderror" placeholder="Masukkan kata sandi baru">
                                    <button type="button" @click="showNewPassword = !showNewPassword"
                                            class="absolute right-2 top-1/2 -translate-y-1/2 px-2.5 py-1 text-[11px] font-medium text-slate-600 hover:text-slate-900 bg-slate-100 hover:bg-slate-200 rounded-[6px] transition-colors">
                                        <span x-text="showNewPassword ? 'Sembunyikan' : 'Lihat'"></span>
                                    </button>
                                </div>
                                @error('new_password')
                                    <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                                @enderror
                            </div>
                            <div>
                                <label class="saas-label">Konfirmasi Kata Sandi Baru</label>
                                <div class="relative">
                                    <input :type="showNewPasswordConfirmation ? 'text' : 'password'" name="new_password_confirmation" x-model="newPasswordConfirmation" autocomplete="new-password" required minlength="8" class="saas-input pr-24" :class="newPasswordConfirmation.length > 0 && newPassword !== newPasswordConfirmation ? 'border-rose-400' : ''" placeholder="Ulangi kata sandi baru">
                                    <button type="button" @click="showNewPasswordConfirmation = !showNewPasswordConfirmation"
                                            class="absolute right-2 top-1/2 -translate-y-1/2 px-2.5 py-1 text-[11px] font-medium text-slate-600 hover:text-slate-900 bg-slate-100 hover:bg-slate-200 rounded-[6px] transition-colors">
                                        <span x-text="showNewPasswordConfirmation ? 'Sembunyikan' : 'Lihat'"></span>
                                    </button>
                                </div>
                                <p x-cloak x-show="newPasswordConfirmation.length > 0 && newPassword !== newPasswordConfirmation" class="mt-1 text-xs text-rose-600">Konfirmasi kata sandi baru belum cocok.</p>
                                <p x-cloak x-show="newPasswordConfirmation.length > 0 && newPassword === newPasswordConfirmation" class="mt-1 text-xs text-emerald-600">Konfirmasi kata sandi baru cocok.</p>
                            </div>
                        </div>
                    </div>

                    <div class="bg-[#F8FAFC] border-t border-[#E2E8F0] px-6 py-3.5 rounded-b-[16px] flex items-center justify-end gap-2.5">
                        <button type="button" @click="resetModalOpen = false" class="btn-secondary text-xs sm:text-sm">Batal</button>
                        <button type="submit" class="btn-primary text-xs sm:text-sm" :disabled="newPasswordConfirmation.length > 0 && newPassword !== newPasswordConfirmation">Simpan Kata Sandi</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-layouts.app>
