<!DOCTYPE html>
<html lang="en" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verify Email — Marketing Tech</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>tailwind.config = { darkMode: 'class' }</script>
    <style>body { background: #020617; }</style>
</head>
<body class="min-h-screen bg-slate-950 flex items-center justify-center px-4">
    <div class="w-full max-w-md">
        <div class="text-center mb-8">
            <h1 class="text-2xl font-bold text-white">Verify your email</h1>
            <p class="text-slate-500 text-sm mt-1">Check your inbox for a verification link.</p>
        </div>

        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-8 shadow-2xl">
            @if (session('status'))
                <div class="mb-4 bg-emerald-500/10 border border-emerald-500/30 rounded-xl px-4 py-3">
                    <p class="text-emerald-400 text-sm">{{ session('status') }}</p>
                </div>
            @endif

            <p class="text-slate-400 text-sm mb-6">
                We sent a verification link to <span class="text-slate-200">{{ auth()->user()?->email }}</span>.
                Click it to activate your account. Didn't get it? Resend below.
            </p>

            <form method="POST" action="{{ route('verification.send') }}">
                @csrf
                <button type="submit"
                        class="w-full bg-violet-600 hover:bg-violet-500 text-white font-medium py-3 rounded-xl transition text-sm">
                    Resend verification email
                </button>
            </form>

            <form method="POST" action="/logout" class="mt-4">
                @csrf
                <button type="submit" class="w-full text-center text-sm text-slate-500 hover:text-slate-400 transition">
                    Sign out
                </button>
            </form>
        </div>
    </div>
</body>
</html>
