<!DOCTYPE html>
<html lang="en" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $posting->title }} — {{ $business->name }}</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>tailwind.config = { darkMode: 'class' }</script>
    <style>body { background: #020617; }</style>
</head>
<body class="min-h-screen bg-slate-950 text-slate-100 px-4 py-12">
    <div class="max-w-2xl mx-auto">
        <a href="{{ route('careers.index', $business->slug) }}" class="text-sm text-violet-400 hover:text-violet-300">← All roles</a>

        <h1 class="text-3xl font-bold text-white mt-4">{{ $posting->title }}</h1>
        <p class="text-slate-500 text-sm mt-1">
            {{ $posting->department ? $posting->department . ' · ' : '' }}{{ ucfirst(str_replace('_', '-', $posting->employment_type)) }} · {{ $posting->location }}
            {{ $posting->salary_range ? ' · ' . $posting->salary_range : '' }}
        </p>

        <div class="prose prose-invert max-w-none text-slate-300 text-sm mt-6 whitespace-pre-line">{{ $posting->description }}</div>

        @if (is_array($posting->requirements) && count($posting->requirements))
            <h3 class="text-white font-semibold mt-6 mb-2">Requirements</h3>
            <ul class="list-disc list-inside text-slate-300 text-sm space-y-1">
                @foreach ($posting->requirements as $req)<li>{{ $req }}</li>@endforeach
            </ul>
        @endif

        {{-- Application form --}}
        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-6 mt-8">
            <h2 class="text-lg font-semibold text-white mb-4">Apply</h2>

            @if (session('status'))
                <div class="mb-4 bg-emerald-500/10 border border-emerald-500/30 rounded-xl px-4 py-3 text-emerald-400 text-sm">{{ session('status') }}</div>
            @endif
            @if ($errors->any())
                <div class="mb-4 bg-red-500/10 border border-red-500/30 rounded-xl px-4 py-3 text-red-400 text-sm">{{ $errors->first() }}</div>
            @endif

            <form method="POST" action="{{ route('careers.apply', [$business->slug, $posting->id]) }}" enctype="multipart/form-data" class="space-y-4">
                @csrf
                <div>
                    <label class="block text-xs text-slate-400 uppercase tracking-wider mb-1.5">Full name</label>
                    <input type="text" name="name" value="{{ old('name') }}" required class="w-full bg-slate-800 border border-slate-700 rounded-xl px-4 py-3 text-white text-sm">
                </div>
                <div>
                    <label class="block text-xs text-slate-400 uppercase tracking-wider mb-1.5">Email</label>
                    <input type="email" name="email" value="{{ old('email') }}" required class="w-full bg-slate-800 border border-slate-700 rounded-xl px-4 py-3 text-white text-sm">
                </div>
                <div>
                    <label class="block text-xs text-slate-400 uppercase tracking-wider mb-1.5">Résumé — paste text</label>
                    <textarea name="cv_text" rows="8" placeholder="Paste your résumé / CV here…" class="w-full bg-slate-800 border border-slate-700 rounded-xl px-4 py-3 text-white text-sm">{{ old('cv_text') }}</textarea>
                </div>
                <div>
                    <label class="block text-xs text-slate-400 uppercase tracking-wider mb-1.5">…or upload a file (.txt / .docx / .pdf)</label>
                    <input type="file" name="resume" accept=".txt,.docx,.pdf" class="w-full text-sm text-slate-300 file:mr-3 file:py-2 file:px-4 file:rounded-lg file:border-0 file:bg-violet-600 file:text-white file:text-sm">
                    <p class="text-xs text-slate-600 mt-1">PDF text can't always be read automatically — if so, please also paste your text above.</p>
                </div>
                <button type="submit" class="w-full bg-violet-600 hover:bg-violet-500 text-white font-medium py-3 rounded-xl transition text-sm">Submit application</button>
            </form>
        </div>
    </div>
</body>
</html>
