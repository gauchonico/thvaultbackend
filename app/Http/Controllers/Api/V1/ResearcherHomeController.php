<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Research\EditionSchedule;
use App\Research\ResearchDigest;
use App\Research\ResearchTopics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The portal's home: a researcher's interests, their Top 5 and the next ePapers. */
class ResearcherHomeController extends Controller
{
    // GET /api/v1/researcher/prefs
    public function prefs(Request $request): JsonResponse
    {
        return response()->json($this->prefsPayload($request->user()->research_prefs));
    }

    // PUT /api/v1/researcher/prefs — also marks onboarding done (or skipped).
    public function updatePrefs(Request $request): JsonResponse
    {
        $data = $request->validate([
            'topics'    => 'present|array|max:20',
            'topics.*'  => ['string', Rule::in(ResearchTopics::slugs())],
            'outlets'   => 'present|array|max:50',
            'outlets.*' => 'string|max:255',
        ]);

        $user = $request->user();
        $prefs = [
            'topics'       => array_values(array_unique($data['topics'])),
            'outlets'      => array_values(array_unique($data['outlets'])),
            'onboarded_at' => $user->research_prefs['onboarded_at'] ?? now()->toIso8601String(),
        ];
        $user->forceFill(['research_prefs' => $prefs])->save();

        return response()->json($this->prefsPayload($prefs));
    }

    // GET /api/v1/researcher/digest?period=daily|weekly
    public function digest(Request $request, ResearchDigest $digest): JsonResponse
    {
        $period = $request->validate([
            'period' => ['nullable', Rule::in(array_keys(ResearchDigest::PERIODS))],
        ])['period'] ?? 'daily';

        return response()->json($digest->forUser($request->user(), $period));
    }

    // GET /api/v1/researcher/editions — latest ePapers and when the next ones are due.
    public function editions(EditionSchedule $schedule): JsonResponse
    {
        return response()->json($schedule->all());
    }

    private function prefsPayload(?array $prefs): array
    {
        return [
            'topics'       => $prefs['topics'] ?? [],
            'outlets'      => $prefs['outlets'] ?? [],
            'onboarded_at' => $prefs['onboarded_at'] ?? null,
            'topic_options' => ResearchTopics::options(),
        ];
    }
}
