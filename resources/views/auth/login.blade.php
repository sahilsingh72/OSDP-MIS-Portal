@extends('layouts.auth', ['title' => 'Sign In'])

@section('content')
<form class="space-y-4" action="{{ route('login.submit') }}" method="POST">
    @csrf

    <div>
        <label for="email" class="block text-xs font-semibold uppercase tracking-wider text-slate-700">
            Official Email Address
        </label>
        <div class="mt-1 relative">
            <input id="email" name="email" type="email" autocomplete="email" required
                value="{{ old('email') }}"
                placeholder="name@osdp.gov.in"
                class="block w-full rounded-xl bg-slate-50 border border-slate-300 px-4 py-2.5 text-sm text-slate-900 placeholder-slate-400 shadow-sm focus:bg-white focus:border-blue-600 focus:ring-2 focus:ring-blue-600/20 focus:outline-none transition">
        </div>
    </div>

    <div>
        <div class="flex items-center justify-between">
            <label for="password" class="block text-xs font-semibold uppercase tracking-wider text-slate-700">
                Password
            </label>
            <a href="{{ route('password.request') }}" class="text-xs font-medium text-blue-600 hover:text-blue-700 hover:underline">
                Forgot password?
            </a>
        </div>
        <div class="mt-1 relative">
            <input id="password" name="password" type="password" autocomplete="current-password" required
                placeholder="••••••••••••"
                class="block w-full rounded-xl bg-slate-50 border border-slate-300 pl-4 pr-11 py-2.5 text-sm text-slate-900 placeholder-slate-400 shadow-sm focus:bg-white focus:border-blue-600 focus:ring-2 focus:ring-blue-600/20 focus:outline-none transition">
            <button type="button" onclick="togglePasswordVisibility()"
                aria-label="Toggle password visibility"
                class="absolute inset-y-0 right-0 flex items-center px-3 text-slate-400 hover:text-slate-600 focus:outline-none cursor-pointer transition">
                <svg id="eye_open_icon" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                    <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                </svg>
                <svg id="eye_closed_icon" class="w-5 h-5 hidden" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M3 3l18 18M10.584 10.587a2 2 0 002.828 2.826M9.878 5.08A9.956 9.956 0 0112 5c4.478 0 8.268 2.943 9.543 7a9.97 9.97 0 01-2.517 4.043m-3.218 1.946A9.956 9.956 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.659-3.04" />
                </svg>
            </button>
        </div>
    </div>

    <div class="flex items-center justify-between">
        <label class="flex items-center space-x-2 text-xs text-slate-600 cursor-pointer font-medium select-none">
            <input type="checkbox" name="remember" class="w-4 h-4 rounded border-slate-300 bg-white text-blue-600 focus:ring-blue-500/20">
            <span>Remember this device</span>
        </label>
    </div>

    <div>
        <button type="submit"
            class="w-full flex justify-center items-center py-2.5 px-4 rounded-xl text-sm font-semibold text-white bg-blue-600 hover:bg-blue-700 shadow-md shadow-blue-600/20 hover:shadow-lg hover:shadow-blue-600/30 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-blue-600 transition">
            Sign In to MIS Portal
        </button>
    </div>
</form>

<!-- Quick Test Login Presets -->
<!-- <div class="mt-5 pt-4 border-t border-slate-200">
    <div class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider mb-2.5 text-center">
        Quick Role Demo Logins (Password: <code class="text-blue-700 bg-blue-50 px-1.5 py-0.5 rounded border border-blue-200 font-mono">Admin@12345</code>)
    </div>
    <div class="grid grid-cols-2 gap-2 text-xs">
        <button type="button" onclick="fillCredentials('admin@osdp.gov.in')"
            class="px-2.5 py-1.5 rounded-lg bg-slate-50 hover:bg-blue-50 text-slate-700 hover:text-blue-900 border border-slate-200 hover:border-blue-300 text-left transition font-medium truncate shadow-sm">
            👑 Super Admin
        </button>
        <button type="button" onclick="fillCredentials('ocac@osdp.gov.in')"
            class="px-2.5 py-1.5 rounded-lg bg-slate-50 hover:bg-blue-50 text-slate-700 hover:text-blue-900 border border-slate-200 hover:border-blue-300 text-left transition font-medium truncate shadow-sm">
            🏛️ OCAC Nodal
        </button>
        <button type="button" onclick="fillCredentials('pmu@osdp.gov.in')"
            class="px-2.5 py-1.5 rounded-lg bg-slate-50 hover:bg-blue-50 text-slate-700 hover:text-blue-900 border border-slate-200 hover:border-blue-300 text-left transition font-medium truncate shadow-sm">
            📊 PMU Manager
        </button>
        <button type="button" onclick="fillCredentials('dc.khordha@osdp.gov.in')"
            class="px-2.5 py-1.5 rounded-lg bg-slate-50 hover:bg-blue-50 text-slate-700 hover:text-blue-900 border border-slate-200 hover:border-blue-300 text-left transition font-medium truncate shadow-sm">
            📍 DC (Khordha)
        </button>
        <button type="button" onclick="fillCredentials('trainer.mohanty@osdp.gov.in')"
            class="px-2.5 py-1.5 rounded-lg bg-slate-50 hover:bg-blue-50 text-slate-700 hover:text-blue-900 border border-slate-200 hover:border-blue-300 text-left transition font-medium truncate shadow-sm">
            🎓 Field Trainer
        </button>
        <button type="button" onclick="fillCredentials('monitor.das@osdp.gov.in')"
            class="px-2.5 py-1.5 rounded-lg bg-slate-50 hover:bg-blue-50 text-slate-700 hover:text-blue-900 border border-slate-200 hover:border-blue-300 text-left transition font-medium truncate shadow-sm">
            🔍 Field Monitor
        </button>
    </div>
</div> -->

<script>
    function fillCredentials(email) {
        document.getElementById('email').value = email;
        document.getElementById('password').value = 'Admin@12345';
    }

    function togglePasswordVisibility() {
        const input = document.getElementById('password');
        const eyeOpen = document.getElementById('eye_open_icon');
        const eyeClosed = document.getElementById('eye_closed_icon');
        const showing = input.type === 'text';

        input.type = showing ? 'password' : 'text';
        eyeOpen.classList.toggle('hidden', !showing);
        eyeClosed.classList.toggle('hidden', showing);
    }
</script>
@endsection
