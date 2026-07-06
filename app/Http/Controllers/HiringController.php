<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\ContentCalendar;
use App\Models\JobPosting;
use App\Models\SystemEvent;
use App\Services\AI\AiTierService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Unified hiring surface: manage job postings + view the candidate pipeline,
 * with a shareable public careers link. Replaces the standalone candidates tab.
 */
class HiringController extends Controller
{
    public function index(Request $request)
    {
        $business = $request->user()->business;

        return view('hiring', [
            'business'    => $business,
            'careersUrl'  => $business ? url('/careers/' . $business->slug) : null,
        ]);
    }

    /** List this tenant's job postings (BusinessScope applies via auth). */
    public function apiJobPostings(): JsonResponse
    {
        $jobs = JobPosting::query()
            ->orderByDesc('created_at')
            ->get(['id', 'title', 'department', 'location', 'employment_type', 'level', 'status', 'created_at'])
            ->map(function ($j) {
                $j->applicants = \App\Models\Candidate::where('applied_job_id', $j->id)->count();
                return $j;
            });

        return response()->json(['jobs' => $jobs]);
    }

    /** Create a job posting (operator-authored; appears on the careers page). */
    public function apiCreateJob(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title'           => 'required|string|max:255',
            'department'      => 'nullable|string|max:255',
            'location'        => 'nullable|string|max:255',
            'employment_type' => 'nullable|string|in:full_time,part_time,contract,internship',
            'level'           => 'nullable|string|in:junior,mid,senior,lead,exec',
            'description'     => 'required|string|max:20000',
            'requirements'    => 'nullable|string|max:5000',
            'salary_range'    => 'nullable|string|max:255',
        ]);

        $job = JobPosting::create([
            'title'           => $validated['title'],
            'department'      => $validated['department'] ?? null,
            'location'        => $validated['location'] ?? 'On-site',
            'employment_type' => $validated['employment_type'] ?? 'full_time',
            'level'           => $validated['level'] ?? 'mid',
            'description'     => $validated['description'],
            'requirements'    => array_values(array_filter(array_map('trim', explode("\n", (string) ($validated['requirements'] ?? ''))))),
            'salary_range'    => $validated['salary_range'] ?? null,
            'status'          => 'active',
            'metadata'        => ['distribution' => 'careers_page'],
        ]);

        return response()->json(['success' => true, 'job' => $job], 201);
    }

    /**
     * "Generate with AI" — draft a job description from just the title (+
     * optional department/location/employment type). Standard tier: solid
     * reasoning, not the expensive creative tier — this is an editable draft,
     * not final public copy. Returns the description for the operator to
     * review/edit before posting; nothing is saved here.
     */
    public function apiGenerateJobDescription(Request $request, AiTierService $ai): JsonResponse
    {
        $validated = $request->validate([
            'title'           => 'required|string|max:255',
            'department'      => 'nullable|string|max:255',
            'location'        => 'nullable|string|max:255',
            'employment_type' => 'nullable|string|in:full_time,part_time,contract,internship',
        ]);

        $business = $request->user()->business;

        $context = array_filter([
            'Role'       => $validated['title'],
            'Department' => $validated['department'] ?? null,
            'Location'   => $validated['location'] ?? null,
            'Type'       => str_replace('_', '-', $validated['employment_type'] ?? 'full_time'),
            'Company'    => $business?->name,
        ]);
        $contextLines = collect($context)->map(fn ($v, $k) => "- {$k}: {$v}")->implode("\n");

        $system = <<<SYS
You are an expert recruiter writing an honest, inclusive job description.

Structure (plain text, not JSON, ready to paste into a job posting):
1. Impact-led opening (1-2 sentences) starting with "You will own..." — what
   the person actually does, not company boilerplate.
2. "What you'll do" — 4 to 6 concrete responsibilities as short bullet points.
3. "Must have" — at most 5 REQUIRED qualifications. Do not require a formal
   degree unless the role is legally or technically essential (e.g. a
   licensed clinician).
4. "Nice to have" — 2 to 4 bonus qualifications, framed as a plus, not a bar
   to applying.
5. Inclusive language throughout — no gendered or age-coded terms, no
   unnecessary jargon; encourage applicants who don't meet every requirement
   to apply anyway.
6. One salary-transparency line, e.g. "Salary: competitive, based on
   experience — discussed openly at interview."
7. A short "How to apply" closing line.

Keep the whole thing under 400 words with clear section headers.
SYS;

        try {
            $resp = $ai->forBusiness($business?->id)->chat(
                tier: 'standard',
                messages: [
                    ['role' => 'user', 'content' => "Write the job description for:\n{$contextLines}"],
                ],
                systemPrompt: $system,
                maxTokens: 1200,
                temperature: 0.7,
                jsonSchema: [
                    'name'   => 'job_description',
                    'schema' => [
                        'type'                 => 'object',
                        'properties'           => ['description' => ['type' => 'string']],
                        'required'             => ['description'],
                        'additionalProperties' => false,
                    ],
                ],
            );
        } catch (\Throwable $e) {
            Log::warning('[HiringController] generate-description failed: ' . $e->getMessage());
            return response()->json(['error' => 'Could not generate a description right now. Try again shortly.'], 500);
        }

        $description = trim((string) ($resp['description'] ?? ''));
        if ($description === '') {
            return response()->json(['error' => 'The AI did not return a usable description.'], 500);
        }

        return response()->json(['description' => $description]);
    }

    public function apiSetJobStatus(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate(['status' => 'required|string|in:active,paused,closed']);
        $job = JobPosting::findOrFail($id);
        $job->update(['status' => $validated['status']]);

        return response()->json(['success' => true, 'job' => $job->fresh()]);
    }

    /**
     * Promote a job to social. Creates ONE pending-moderation ContentCalendar
     * draft per requested platform — it then flows through the normal approval +
     * scheduled-publishing pipeline (nothing is published directly here).
     */
    public function apiPromoteJob(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'platforms'   => 'required|array|min:1',
            'platforms.*' => 'string|in:linkedin,facebook',
            'note'        => 'nullable|string|max:1000',
        ]);

        // BusinessScope (auth) ensures the operator can only promote their own job.
        $job = JobPosting::findOrFail($id);
        $business = Business::find($job->business_id);

        $careersUrl = ($business && $business->careers_domain)
            ? 'https://' . $business->careers_domain
            : url('/careers/' . ($business?->slug ?? ''));

        $platforms = array_values(array_unique($validated['platforms']));
        $created = [];

        foreach ($platforms as $platform) {
            $entry = ContentCalendar::create([
                'business_id'       => $job->business_id,
                'title'             => 'Hiring: ' . $job->title,
                'platform'          => $platform,
                'content_type'      => 'post',
                'status'            => 'draft',
                'moderation_status' => 'pending',
                'draft_content'     => $this->buildRecruitmentPost($job, $platform, $careersUrl, $validated['note'] ?? null),
                'metadata'          => [
                    'source'         => 'job_promotion',
                    'job_posting_id' => $job->id,
                ],
            ]);
            $created[] = $entry->id;
        }

        SystemEvent::emit(
            'hiring.job.promoted',
            "Promoted job \"{$job->title}\" to " . implode(', ', $platforms),
            'info',
            'hiring',
            $job->id,
            JobPosting::class,
            ['platforms' => $platforms, 'entries' => $created],
        );

        return response()->json([
            'success'  => true,
            'created'  => count($created),
            'message'  => 'Draft recruitment posts created — approve them in your content calendar.',
        ], 201);
    }

    /** A decent, honest recruitment post template (role, hook, link, hashtags). */
    private function buildRecruitmentPost(JobPosting $job, string $platform, string $careersUrl, ?string $note): string
    {
        $locationBits = array_filter([$job->department, $job->location]);
        $where = $locationBits ? ' (' . implode(' · ', $locationBits) . ')' : '';

        // 1–2 line hook from the first sentence(s) of the job description.
        $desc = trim((string) preg_replace('/\s+/', ' ', (string) $job->description));
        $hook = '';
        if ($desc !== '') {
            $sentences = preg_split('/(?<=[.!?])\s+/', $desc) ?: [];
            $hook = trim(implode(' ', array_slice($sentences, 0, 2)));
            if (mb_strlen($hook) > 240) {
                $hook = mb_substr($hook, 0, 237) . '…';
            }
        }

        $lines = ["We're hiring: {$job->title}{$where}"];
        if ($hook !== '') {
            $lines[] = '';
            $lines[] = $hook;
        }
        if ($note = trim((string) $note)) {
            $lines[] = '';
            $lines[] = $note;
        }
        $lines[] = '';
        $lines[] = "Apply here: {$careersUrl}";
        $lines[] = '';
        $lines[] = $this->recruitmentHashtags($job, $platform);

        return trim(implode("\n", $lines));
    }

    private function recruitmentHashtags(JobPosting $job, string $platform): string
    {
        $tags = ['#Hiring', '#JobOpening'];
        if ($job->department) {
            $tags[] = '#' . preg_replace('/[^A-Za-z0-9]/', '', ucwords((string) $job->department));
        }
        $tags[] = $platform === 'linkedin' ? '#Careers' : '#NowHiring';

        return implode(' ', array_slice(array_values(array_unique($tags)), 0, 3));
    }
}
