<!DOCTYPE html>
<html lang="en" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Set New Password — Marketing Tech</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>tailwind.config = { darkMode: 'class' }</script>
    <style>body { background: #020617; }</style>
</head>
<body class="min-h-screen bg-slate-950 flex items-center justify-center px-4">
    <div class="w-full max-w-md">
        <div class="text-center mb-8">
            <h1 class="text-2xl font-bold text-white">Choose a new password</h1>
            <p class="text-slate-500 text-sm mt-1">Make it at least 8 characters.</p>
        </div>

        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-8 shadow-2xl">
            @if ($errors->any())
                <div class="mb-4 bg-red-500/10 border border-red-500/30 rounded-xl px-4 py-3">
                    <p class="text-red-400 text-sm">{{ $errors->first() }}</p>
                </div>
            @endif

            <form method="POST" action="/reset-password" class="space-y-4">
                @csrf
                <input type="hidden" name="token" value="{{ $token }}">
                <div>
                    <label class="block text-xs text-slate-400 uppercase tracking-wider mb-1.5">Email address</label>
                    <input type="email" name="email" value="{{ old('email', $email) }}" required
                           class="w-full bg-slate-800 border border-slate-700 rounded-xl px-4 py-3 text-white placeholder-slate-500 focus:outline-none focus:border-violet-500 transition text-sm">
                </div>
                <div>
                    <label class="block text-xs text-slate-400 uppercase tracking-wider mb-1.5">New password</label>
                    <input type="password" name="password" required autofocus
                           class="w-full bg-slate-800 border border-slate-700 rounded-xl px-4 py-3 text-white placeholder-slate-500 focus:outline-none focus:border-violet-500 transition text-sm"
                           placeholder="••••••••">
                </div>
                <div>
                    <label class="block text-xs text-slate-400 uppercase tracking-wider mb-1.5">Confirm new password</label>
                    <input type="password" name="password_confirmation" required
                           class="w-full bg-slate-800 border border-slate-700 rounded-xl px-4 py-3 text-white placeholder-slate-500 focus:outline-none focus:border-violet-500 transition text-sm"
                           placeholder="••••••••">
                </div>
                <button type="submit"
                        class="w-full bg-violet-600 hover:bg-violet-500 text-white font-medium py-3 rounded-xl transition text-sm mt-2">
                    Reset password
                </button>
            </form>
        </div>
    </div>
</body>
</html>
