<!DOCTYPE html>
<html lang="en" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset Password — Marketing Tech</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>tailwind.config = { darkMode: 'class' }</script>
    <style>body { background: #020617; }</style>
</head>
<body class="min-h-screen bg-slate-950 flex items-center justify-center px-4">
    <div class="w-full max-w-md">
        <div class="text-center mb-8">
            <h1 class="text-2xl font-bold text-white">Forgot your password?</h1>
            <p class="text-slate-500 text-sm mt-1">We'll email you a secure reset link.</p>
        </div>

        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-8 shadow-2xl">
            @if (session('status'))
                <div class="mb-4 bg-emerald-500/10 border border-emerald-500/30 rounded-xl px-4 py-3">
                    <p class="text-emerald-400 text-sm">{{ session('status') }}</p>
                </div>
            @endif
            @if ($errors->any())
                <div class="mb-4 bg-red-500/10 border border-red-500/30 rounded-xl px-4 py-3">
                    <p class="text-red-400 text-sm">{{ $errors->first() }}</p>
                </div>
            @endif

            <form method="POST" action="/forgot-password" class="space-y-4">
                @csrf
                <div>
                    <label class="block text-xs text-slate-400 uppercase tracking-wider mb-1.5">Email address</label>
                    <input type="email" name="email" value="{{ old('email') }}" required autofocus
                           class="w-full bg-slate-800 border border-slate-700 rounded-xl px-4 py-3 text-white placeholder-slate-500 focus:outline-none focus:border-violet-500 transition text-sm"
                           placeholder="you@company.com">
                </div>
                <button type="submit"
                        class="w-full bg-violet-600 hover:bg-violet-500 text-white font-medium py-3 rounded-xl transition text-sm mt-2">
                    Email password reset link
                </button>
            </form>

            <p class="text-center text-sm text-slate-500 mt-6">
                <a href="/login" class="text-violet-400 hover:text-violet-300 transition">Back to sign in</a>
            </p>
        </div>
    </div>
</body>
</html>
