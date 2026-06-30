<?php

namespace App\Http\Controllers;

use App\Models\JobPosting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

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

    public function apiSetJobStatus(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate(['status' => 'required|string|in:active,paused,closed']);
        $job = JobPosting::findOrFail($id);
        $job->update(['status' => $validated['status']]);

        return response()->json(['success' => true, 'job' => $job->fresh()]);
    }
}
