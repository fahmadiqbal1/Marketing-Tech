<?php

namespace App\Http\Controllers;

use App\Jobs\ScreenCandidateJob;
use App\Models\Business;
use App\Models\Candidate;
use App\Models\JobPosting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/**
 * Public, per-tenant careers site + application intake. No auth — applicants are
 * external. Tenant is resolved from the slug, and every created record is scoped
 * to that business explicitly (BusinessScope only auto-filters for authed users).
 */
class CareersController extends Controller
{
    private function business(string $slug): Business
    {
        return Business::where('slug', $slug)->where('is_active', true)->firstOrFail();
    }

    public function index(string $businessSlug)
    {
        $business = $this->business($businessSlug);
        $jobs = JobPosting::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('status', 'active')
            ->orderByDesc('created_at')
            ->get(['id', 'title', 'department', 'location', 'employment_type', 'level']);

        return view('careers.index', compact('business', 'jobs'));
    }

    public function show(string $businessSlug, string $job)
    {
        $business = $this->business($businessSlug);
        $posting = JobPosting::withoutGlobalScopes()
            ->where('business_id', $business->id)->where('status', 'active')
            ->findOrFail($job);

        return view('careers.show', compact('business', 'posting'));
    }

    public function apply(Request $request, string $businessSlug, string $job)
    {
        $business = $this->business($businessSlug);
        $posting = JobPosting::withoutGlobalScopes()
            ->where('business_id', $business->id)->where('status', 'active')
            ->findOrFail($job);

        $validated = $request->validate([
            'name'    => 'required|string|max:255',
            'email'   => 'required|email|max:255',
            'cv_text' => 'nullable|string|max:50000',
            'resume'  => 'nullable|file|mimes:txt,docx,pdf|max:5120',
        ]);

        $cv = trim((string) ($validated['cv_text'] ?? ''));
        if ($cv === '' && $request->hasFile('resume')) {
            $cv = $this->extractText($request->file('resume'));
        }

        if ($cv === '') {
            return back()->withInput()->withErrors([
                'cv_text' => 'Please paste your résumé text, or upload a .txt or .docx file (PDF text could not be read).',
            ]);
        }

        $candidate = $this->createCandidate($business->id, $posting->id, $validated['name'], $validated['email'], $cv, 'careers');
        ScreenCandidateJob::dispatch($candidate->id);

        return redirect()->route('careers.show', [$businessSlug, $job])
            ->with('status', 'Thanks! Your application has been received.');
    }

    /** Provider-agnostic inbound-email intake (Mailgun / Postmark / SendGrid). */
    public function inboundEmail(Request $request, string $businessSlug): JsonResponse
    {
        $business = $this->business($businessSlug);

        $body = (string) ($request->input('body-plain')
            ?? $request->input('TextBody')
            ?? $request->input('text')
            ?? $request->input('stripped-text')
            ?? '');
        $from = (string) ($request->input('from') ?? $request->input('From') ?? $request->input('sender') ?? '');
        $subject = (string) ($request->input('subject') ?? $request->input('Subject') ?? 'Application');

        if (trim($body) === '') {
            return response()->json(['ok' => true, 'skipped' => 'empty body']);
        }

        // Parse "Name <email>" from the From header.
        $email = '';
        $name = $from;
        if (preg_match('/^(.*)<([^>]+)>/', $from, $m)) {
            $name = trim($m[1], " \"'") ?: $m[2];
            $email = trim($m[2]);
        } elseif (filter_var($from, FILTER_VALIDATE_EMAIL)) {
            $email = $from;
            $name = strstr($from, '@', true) ?: $from;
        }

        $job = JobPosting::withoutGlobalScopes()
            ->where('business_id', $business->id)->where('status', 'active')
            ->orderByDesc('created_at')->first();

        $candidate = $this->createCandidate(
            $business->id, $job?->id, $name ?: 'Email applicant', $email ?: null,
            "Subject: {$subject}\n\n{$body}", 'email'
        );
        ScreenCandidateJob::dispatch($candidate->id);

        return response()->json(['ok' => true, 'candidate_id' => $candidate->id]);
    }

    private function createCandidate(string $businessId, ?string $jobId, string $name, ?string $email, string $cv, string $source): Candidate
    {
        return Candidate::withoutGlobalScopes()->create([
            'business_id'    => $businessId,
            'applied_job_id' => $jobId,
            'name'           => $name,
            'email'          => $email,
            'cv_raw'         => $cv,
            'source'         => $source,
            'pipeline_stage' => 'applied',
        ]);
    }

    /** Extract text from .txt / .docx natively (no extra deps). PDF → empty (paste required). */
    private function extractText(UploadedFile $file): string
    {
        $ext = strtolower($file->getClientOriginalExtension());

        if ($ext === 'txt') {
            return trim((string) file_get_contents($file->getRealPath()));
        }

        if ($ext === 'docx') {
            $zip = new \ZipArchive();
            if ($zip->open($file->getRealPath()) === true) {
                $xml = $zip->getFromName('word/document.xml');
                $zip->close();
                if ($xml) {
                    $xml = str_replace(['</w:p>', '<w:br/>', '<w:tab/>'], ["\n", "\n", "\t"], $xml);
                    return trim(html_entity_decode(strip_tags($xml)));
                }
            }
        }

        return ''; // PDF/other — applicant must paste text
    }
}
