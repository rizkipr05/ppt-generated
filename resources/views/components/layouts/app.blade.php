@props([
    'title' => 'AI SOAP Generator',
    'subtitle' => null,
])

@php
    $user = auth()->user();
    $isAdmin = $user?->isAdmin() ?? false;
    $hospitalName = app(\App\Services\SystemSettingService::class)->get('hospital_name', config('ai_soap.hospital.name', 'RSUD Harapan Medika'));
@endphp

<!DOCTYPE html>
<html lang="id" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title }} — {{ $hospitalName }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="h-full bg-[#F8FAFC] text-[#1E293B] overflow-x-hidden" x-data="{ sidebarOpen: false, sidebarCollapsed: false }">
<div class="min-h-screen flex overflow-x-hidden">
    {{-- Mobile Backdrop --}}
    <div x-show="sidebarOpen" x-transition.opacity @click="sidebarOpen = false"
         class="fixed inset-0 z-40 bg-slate-900/40 lg:hidden" x-cloak></div>

    {{-- Left Sidebar --}}
    <aside :class="[
            sidebarOpen ? 'translate-x-0' : '-translate-x-full lg:translate-x-0',
            sidebarCollapsed ? 'lg:w-20' : 'lg:w-64'
        ]"
        class="fixed inset-y-0 left-0 z-50 w-64 bg-white border-r border-[#E2E8F0] flex flex-col transition-all duration-200">
        {{-- Brand Header --}}
        <div :class="sidebarCollapsed ? 'lg:px-2 lg:justify-center' : ''"
             class="h-16 px-4 flex items-center justify-between border-b border-[#E2E8F0]">
            <a href="{{ route($user->dashboardRouteName()) }}"
               class="flex items-center gap-3 min-w-0"
               title="AI SOAP">
                <div class="w-9 h-9 rounded-[10px] bg-[#2563EB] text-white flex items-center justify-center shrink-0">
                    <i data-lucide="stethoscope" class="w-5 h-5"></i>
                </div>
                <div :class="sidebarCollapsed ? 'lg:hidden' : ''" class="min-w-0">
                    <p class="text-sm font-bold text-[#1E293B] truncate">AI SOAP</p>
                    
                </div>
            </a>
            <button type="button" @click="sidebarCollapsed = true"
                    :class="sidebarCollapsed ? 'lg:hidden' : 'lg:inline-flex'"
                    class="hidden p-1.5 rounded-lg text-slate-400 hover:text-slate-600 hover:bg-slate-100 shrink-0 transition-colors"
                    title="Perkecil Sidebar">
                <i data-lucide="panel-left-close" class="w-4 h-4"></i>
            </button>
            <button type="button" @click="sidebarOpen = false"
                    class="lg:hidden p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 shrink-0">
                <i data-lucide="x" class="w-5 h-5"></i>
            </button>
        </div>

        {{-- Expand Button (Desktop Collapsed State) --}}
        <div x-show="sidebarCollapsed" x-cloak class="hidden lg:block px-3 pt-3">
            <button type="button" @click="sidebarCollapsed = false"
                    class="w-full flex items-center justify-center py-2.5 rounded-[10px] text-slate-500 hover:text-[#2563EB] hover:bg-blue-50 border border-[#E2E8F0] bg-slate-50/70 transition-colors cursor-pointer"
                    title="Perluas Sidebar">
                <i data-lucide="panel-left-open" class="w-[18px] h-[18px] shrink-0"></i>
            </button>
        </div>

        {{-- Navigation --}}
        <nav class="flex-1 overflow-y-auto px-3 py-4 space-y-1">
            @if($isAdmin)
                @php
                    $adminMenu = [
                        ['label' => 'Dashboard', 'route' => 'admin.dashboard', 'match' => 'admin.dashboard', 'icon' => 'layout-dashboard'],
                        ['label' => 'Manajemen Pengguna', 'route' => 'admin.users.index', 'match' => 'admin.users.*', 'icon' => 'users'],
                        ['label' => 'Data Pasien', 'route' => 'admin.patients.index', 'match' => 'admin.patients.*', 'icon' => 'heart-pulse'],
                        ['label' => 'Riwayat SOAP', 'route' => 'admin.soap-records.index', 'match' => 'admin.soap-records.*', 'icon' => 'file-text'],
                        ['label' => 'Template PowerPoint', 'route' => 'admin.ppt-templates.index', 'match' => 'admin.ppt-templates.*', 'icon' => 'presentation'],
                        ['label' => 'Pengaturan AI & OCR', 'route' => 'admin.ai-settings.index', 'match' => 'admin.ai-settings.*', 'icon' => 'cpu'],
                        ['label' => 'Laporan', 'route' => 'admin.reports.index', 'match' => 'admin.reports.*', 'icon' => 'bar-chart-3'],
                        ['label' => 'Pengaturan Sistem', 'route' => 'admin.system-settings.index', 'match' => 'admin.system-settings.*', 'icon' => 'settings'],
                    ];
                @endphp

                @foreach($adminMenu as $item)
                    @php $active = request()->routeIs($item['match']); @endphp
                    <a href="{{ route($item['route']) }}"
                       title="{{ $item['label'] }}"
                       :class="sidebarCollapsed ? 'lg:justify-center lg:px-0' : ''"
                       class="flex items-center gap-3 px-3 py-2.5 rounded-[10px] text-sm font-medium transition-colors {{ $active ? 'bg-blue-50 text-[#2563EB] font-semibold' : 'text-slate-600 hover:bg-slate-50 hover:text-[#1E293B]' }}">
                        <i data-lucide="{{ $item['icon'] }}" class="w-[18px] h-[18px] shrink-0 {{ $active ? 'text-[#2563EB]' : 'text-slate-400' }}"></i>
                        <span :class="sidebarCollapsed ? 'lg:hidden' : ''" class="truncate">{{ $item['label'] }}</span>
                    </a>
                @endforeach
            @else
                @php
                    $doctorMenu = [
                        ['label' => 'Dashboard', 'route' => 'doctor.dashboard', 'match' => 'doctor.dashboard', 'icon' => 'layout-dashboard'],
                        ['label' => 'Buat SOAP', 'route' => 'doctor.soap.create', 'match' => 'doctor.soap.create', 'icon' => 'file-plus-2'],
                        ['label' => 'Riwayat SOAP', 'route' => 'doctor.soap.index', 'match' => ['doctor.soap.index', 'doctor.soap.show', 'doctor.soap.edit', 'doctor.soap.review'], 'icon' => 'clipboard-list'],
                        ['label' => 'Profil Saya', 'route' => 'doctor.profile.edit', 'match' => 'doctor.profile.*', 'icon' => 'user-cog'],
                    ];
                @endphp

                @foreach($doctorMenu as $item)
                    @php $active = request()->routeIs($item['match']); @endphp
                    <a href="{{ route($item['route']) }}"
                       title="{{ $item['label'] }}"
                       :class="sidebarCollapsed ? 'lg:justify-center lg:px-0' : ''"
                       class="flex items-center gap-3 px-3 py-2.5 rounded-[10px] text-sm font-medium transition-colors {{ $active ? 'bg-blue-50 text-[#2563EB] font-semibold' : 'text-slate-600 hover:bg-slate-50 hover:text-[#1E293B]' }}">
                        <i data-lucide="{{ $item['icon'] }}" class="w-[18px] h-[18px] shrink-0 {{ $active ? 'text-[#2563EB]' : 'text-slate-400' }}"></i>
                        <span :class="sidebarCollapsed ? 'lg:hidden' : ''" class="truncate">{{ $item['label'] }}</span>
                    </a>
                @endforeach
            @endif
        </nav>
        
        {{-- Sidebar Footer --}}


        {{-- Logout Footer --}}
        <div class="p-3 border-t border-[#E2E8F0]">
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit"
                        title="Logout"
                        :class="sidebarCollapsed ? 'lg:justify-center lg:px-0' : ''"
                        class="w-full flex items-center gap-3 px-3 py-2.5 rounded-[10px] text-sm font-medium text-rose-600 hover:bg-rose-50 transition-colors cursor-pointer">
                    <i data-lucide="log-out" class="w-[18px] h-[18px] shrink-0"></i>
                    <span :class="sidebarCollapsed ? 'lg:hidden' : ''">Logout</span>
                </button>
            </form>
        </div>
    </aside>

    {{-- Main Content Wrapper --}}
    <div :class="sidebarCollapsed ? 'lg:pl-20' : 'lg:pl-64'" class="flex-1 flex flex-col min-w-0 overflow-x-hidden transition-all duration-200">
        {{-- Top Navbar --}}
        <header class="sticky top-0 z-30 h-16 bg-white/95 backdrop-blur border-b border-[#E2E8F0] px-4 sm:px-6 lg:px-8 flex items-center justify-between">
            <div class="flex items-center gap-3 min-w-0">
                <button type="button" @click="sidebarOpen = true"
                        class="lg:hidden p-2 rounded-lg border border-[#E2E8F0] text-slate-600 hover:bg-slate-50 cursor-pointer"
                        title="Buka Menu">
                    <i data-lucide="menu" class="w-5 h-5"></i>
                </button>
                <button type="button" x-show="sidebarCollapsed" x-cloak @click="sidebarCollapsed = false"
                        class="hidden lg:inline-flex items-center gap-1.5 p-2 rounded-lg border border-[#E2E8F0] text-slate-600 hover:text-[#2563EB] hover:bg-blue-50 transition-colors cursor-pointer"
                        title="Buka Kembali Sidebar">
                    <i data-lucide="panel-left-open" class="w-4 h-4"></i>
                </button>
                <div class="min-w-0">
                    <h1 class="text-base sm:text-lg font-bold text-[#1E293B] truncate">{{ $title }}</h1>
                    @if($subtitle)
                        <p class="text-xs text-slate-500 truncate hidden sm:block">{{ $subtitle }}</p>
                    @endif
                </div>
            </div>

            <div class="flex items-center gap-3">
                @if(! $isAdmin)
                    <a href="{{ route('doctor.soap.create') }}" class="hidden sm:inline-flex btn-primary text-xs py-2 px-3">
                        <i data-lucide="plus" class="w-4 h-4"></i>
                        Buat SOAP Baru
                    </a>
                @endif

                <div class="flex items-center gap-2.5 pl-3 border-l border-[#E2E8F0]">
                    <div class="w-8 h-8 rounded-full bg-blue-50 text-[#2563EB] flex items-center justify-center text-xs font-bold border border-blue-100">
                        {{ strtoupper(substr($user->name, 0, 2)) }}
                    </div>
                    <div class="hidden sm:block text-right">
                        <p class="text-xs font-semibold text-[#1E293B] leading-tight">{{ $user->name }}</p>
                        <p class="text-[11px] text-slate-500">{{ $user->role?->display_name }}</p>
                    </div>
                </div>
            </div>
        </header>

        {{-- Page Content --}}
        <main class="flex-1 p-4 sm:p-6 lg:p-8 w-full space-y-6">
            @if(session('error'))
                <x-alert type="error" title="Terjadi Kesalahan" :message="session('error')" :dismissible="true" />
            @endif
            @if($errors->any())
                <x-alert type="error" title="Validasi Input" :dismissible="true" message="Terdapat kesalahan pada input yang dikirim. Silakan periksa kolom di bawah.">
                    <ul class="mt-1.5 list-disc list-inside text-xs space-y-0.5">
                        @foreach($errors->all() as $err)
                            <li>{{ $err }}</li>
                        @endforeach
                    </ul>
                </x-alert>
            @endif

            {{ $slot }}
        </main>
    </div>
</div>

<x-toast />
<x-confirm-modal />
<x-loading-modal />
</body>
</html>
