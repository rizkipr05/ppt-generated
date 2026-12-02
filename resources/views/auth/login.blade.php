@php
    $hospitalName = app(\App\Services\SystemSettingService::class)->get('hospital_name', config('ai_soap.hospital.name', 'RSUD Harapan Medika'));
@endphp

<x-layouts.guest title="Masuk — AI SOAP Generator">
    <div class="w-full max-w-md space-y-6">
        <div class="text-center">
            <div class="w-12 h-12 rounded-[12px] bg-[#2563EB] text-white flex items-center justify-center mx-auto shadow-sm">
                <i data-lucide="stethoscope" class="w-6 h-6"></i>
            </div>
            <h1 class="mt-4 text-2xl font-bold text-[#1E293B] tracking-tight">AI SOAP Generator</h1>
            <p class="mt-1 text-sm text-slate-500">Sistem Otomatisasi Morning Report</p>
        </div>

        <div class="saas-card p-6 sm:p-7 space-y-5">
            @if(session('success'))
                <x-alert type="success" :message="session('success')" />
            @endif
            @if($errors->any())
                <x-alert type="error" :message="$errors->first()" />
            @endif

            <form method="POST" action="{{ route('login.attempt') }}" class="space-y-4">
                @csrf

                <div>
                    <label for="email" class="saas-label">Email Instansi</label>
                    <input id="email" name="email" type="email" value="{{ old('email') }}" required autofocus
                           class="saas-input" placeholder="nama@rs-demo.local">
                </div>

                <div>
                    <label for="password" class="saas-label">Kata Sandi</label>
                    <input id="password" name="password" type="password" required
                           class="saas-input" placeholder="Masukkan kata sandi">
                </div>

                <div class="flex items-center justify-between text-xs">
                    <label class="inline-flex items-center gap-2 text-slate-600 cursor-pointer">
                        <input type="checkbox" name="remember" value="1" class="rounded border-slate-300 text-[#2563EB] focus:ring-[#2563EB]">
                        <span>Ingat sesi saya</span>
                    </label>
                </div>

                <button type="submit" class="w-full btn-primary py-2.5">
                    <i data-lucide="log-in" class="w-4 h-4"></i>
                    Masuk ke Dashboard
                </button>
            </form>
            <p class="text-xs text-slate-500 text-center">
                &copy; {{ date('Y') }} {{ $hospitalName }}. All rights reserved.
            </p>
        </div>
    </div>
</x-layouts.guest>
