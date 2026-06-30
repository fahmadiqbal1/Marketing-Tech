<!DOCTYPE html>
<html lang="en" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Careers — {{ $business->name }}</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>tailwind.config = { darkMode: 'class' }</script>
    <style>body { background: #020617; }</style>
</head>
<body class="min-h-screen bg-slate-950 text-slate-100 px-4 py-12">
    <div class="max-w-3xl mx-auto">
        <div class="mb-10">
            <h1 class="text-3xl font-bold text-white">Careers at {{ $business->name }}</h1>
            <p class="text-slate-400 mt-2">Open roles — apply directly below.</p>
        </div>

        @forelse ($jobs as $job)
            <a href="{{ route('careers.show', [$business->slug, $job->id]) }}"
               class="block bg-slate-900 border border-slate-800 hover:border-violet-500/50 rounded-2xl p-5 mb-4 transition">
                <div class="flex items-center justify-between">
                    <div>
                        <h2 class="text-lg font-semibold text-white">{{ $job->title }}</h2>
                        <p class="text-slate-500 text-sm mt-1">
                            {{ $job->department ? $job->department . ' · ' : '' }}{{ ucfirst(str_replace('_', '-', $job->employment_type)) }} · {{ $job->location }}
                        </p>
                    </div>
                    <span class="text-violet-400 text-sm">Apply →</span>
                </div>
            </a>
        @empty
            <div class="bg-slate-900 border border-slate-800 rounded-2xl p-8 text-center text-slate-400">
                No open positions right now. Check back soon.
            </div>
        @endforelse
    </div>
</body>
</html>
