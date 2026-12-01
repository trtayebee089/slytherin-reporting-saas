<?php

namespace App\Http\Controllers\Api;

use App\Enums\Permission;
use App\Enums\TargetMetric;
use App\Http\Controllers\Controller;
use App\Http\Requests\ClientScopedRequest;
use App\Http\Requests\Targets\CopyTargetsRequest;
use App\Http\Requests\Targets\CreateTargetPlanRequest;
use App\Http\Requests\Targets\TargetFeedbackRequest;
use App\Http\Requests\Targets\TargetMonthRequest;
use App\Http\Requests\Targets\TargetNoteRequest;
use App\Http\Requests\Targets\TargetSummaryRequest;
use App\Http\Requests\Targets\UpdateParentForecastsRequest;
use App\Http\Requests\Targets\UpdateTargetPlanRequest;
use App\Models\TargetPlan;
use App\Services\Targets\TargetBreakdownService;
use App\Services\Targets\TargetForecastService;
use App\Services\Targets\TargetPerformanceService;
use App\Services\Targets\TargetPlanService;
use App\Support\Targets\PeriodSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Target Planner. Reads need targets.view, writes targets.manage (routes); every request is
 * scoped to ?client=… and plans addressed by id are looked up inside that client. Net profit
 * targets and actuals are only returned to users with profit.view.
 */
class TargetController extends Controller
{
    // Resolved per call, not in the constructor: route-cached controllers would otherwise keep
    // the per-request reporting caches (DataFreshness, MetricsRepository) of an earlier request
    private function plans(): TargetPlanService
    {
        return app(TargetPlanService::class);
    }

    private function tracker(): TargetPerformanceService
    {
        return app(TargetPerformanceService::class);
    }

    /** @return list<string> */
    private function visible(Request $request): array
    {
        return array_map(fn (TargetMetric $m) => $m->value, TargetMetric::visibleTo($request->user()));
    }

    private function canEdit(Request $request): bool
    {
        return $request->user()->hasPermission(Permission::TargetsManage);
    }

    /** GET /targets/plans: every plan of the client (newest month first), for the history list */
    public function index(ClientScopedRequest $request): JsonResponse
    {
        $request->validate(['marketplace' => ['nullable', 'string', 'max:3']]);
        $mp = $request->query('marketplace') ? strtoupper((string) $request->query('marketplace')) : null;
        $visible = $this->visible($request);

        $rows = TargetPlan::query()->with('updater:id,name')
            ->withCount(['values' => fn ($q) => $q->whereIn('metric', $visible)])
            ->where('client_id', $request->client()->id)
            ->when($mp, fn ($q) => $q->where('marketplace', $mp))
            ->orderByDesc('year')->orderByDesc('month')->orderBy('marketplace')
            ->limit(240)->get()
            ->map(fn (TargetPlan $p) => [
                'id' => $p->id,
                'marketplace' => $p->marketplace,
                'month' => $p->monthKey(),
                'currency' => $p->currency,
                'targetCount' => (int) $p->values_count,
                'updatedBy' => $p->updater?->name,
                'updatedAt' => $p->updated_at?->toIso8601ZuluString(),
            ]);

        return response()->json($rows->values()->all());
    }

    /** GET /targets/plan: the plan of a month (null when none yet, with the default periods) */
    public function show(TargetMonthRequest $request): JsonResponse
    {
        [$year, $month] = $request->yearMonth();
        $client = $request->client();
        $mp = $request->marketplace();
        $plan = $this->plans()->find($client, $mp, $year, $month);
        $prev = CarbonImmutable::create($year, $month, 1)->subMonth();
        $prevPlan = $this->plans()->find($client, $mp, $prev->year, $prev->month);

        return response()->json([
            'plan' => $plan ? TargetPlanService::serialize($plan, $this->visible($request)) : null,
            'periods' => $plan ? TargetPlanService::serialize($plan, [])['periods'] : PeriodSchedule::periods($year, $month),
            'currency' => TargetPlanService::currencyFor($client, $mp),
            'metrics' => array_map(fn (TargetMetric $m) => $m->definition(), TargetMetric::visibleTo($request->user())),
            'canEdit' => $this->canEdit($request),
            'previousMonth' => [
                'month' => PeriodSchedule::monthKey($prev->year, $prev->month),
                'hasTargets' => $prevPlan !== null && $prevPlan->values->isNotEmpty(),
            ],
        ]);
    }

    /** POST /targets/plans */
    public function store(CreateTargetPlanRequest $request): JsonResponse
    {
        $plan = $this->plans()->create($request->client(), $request->user(), $request->payload());

        return response()->json(TargetPlanService::serialize($plan, $this->visible($request)), 201);
    }

    /** PUT /targets/plans/{id} */
    public function update(UpdateTargetPlanRequest $request): JsonResponse
    {
        $plan = $this->plans()->update($request->plan(), $request->user(), $request->payload());

        return response()->json(TargetPlanService::serialize($plan, $this->visible($request)));
    }

    /** POST /targets/plans/copy: previous month's targets into the given month */
    public function copy(CopyTargetsRequest $request): JsonResponse
    {
        $plan = $this->plans()->copyPrevious($request->client(), $request->user(), $request->payload());

        return response()->json(TargetPlanService::serialize($plan, $this->visible($request)), 201);
    }

    /** GET /targets/plans/{id}/history: changes and notes, newest first */
    public function history(ClientScopedRequest $request, int $id): JsonResponse
    {
        $plan = $this->plans()->findById($request->client(), $id);

        return response()->json($this->plans()->history($plan, $this->visible($request)));
    }

    /** POST /targets/plans/{id}/notes */
    public function storeNote(TargetNoteRequest $request, int $id): JsonResponse
    {
        $plan = $this->plans()->findById($request->client(), $id);
        if ($request->validated('period') !== null && $request->validated('period') > $plan->periods->count()) {
            return response()->json(['message' => 'This plan has '.$plan->periods->count().' periods.', 'errors' => ['period' => ['Unknown period.']]], 422);
        }

        return response()->json(TargetPlanService::note($this->plans()->addNote($plan, $request->user(), $request->validated())), 201);
    }

    /** GET /targets/performance: target vs actual for the month and each period */
    public function performance(TargetMonthRequest $request): JsonResponse
    {
        [$year, $month] = $request->yearMonth();

        return response()->json($this->tracker()->performance($request->client(), $request->user(), $request->marketplace(), $year, $month)
            + ['canEdit' => $this->canEdit($request)]);
    }

    /** GET /targets/breakdown: the month as account and parent-ASIN blocks with LY and previous-window comparisons */
    public function breakdown(TargetMonthRequest $request): JsonResponse
    {
        [$year, $month] = $request->yearMonth();

        return response()->json(app(TargetBreakdownService::class)->breakdown($request->client(), $request->user(), $request->marketplace(), $year, $month));
    }

    /** PUT /targets/feedback: the user's side (BD team or client) of one feedback slot */
    public function feedback(TargetFeedbackRequest $request): JsonResponse
    {
        [$year, $month] = $request->yearMonth();
        app(TargetBreakdownService::class)->saveFeedback(
            $request->client(), $request->user(), $request->marketplace(), $year, $month,
            $request->validated('parent'), $request->validated('period'), $request->validated('body'),
        );

        return response()->json(['ok' => true]);
    }

    /** GET /targets/forecasts: each parent's forecast setting, its bases and current forecast */
    public function forecasts(TargetMonthRequest $request): JsonResponse
    {
        [$year, $month] = $request->yearMonth();

        return response()->json(app(TargetForecastService::class)->editor($request->client(), $request->marketplace(), $year, $month)
            + ['canEdit' => $this->canEdit($request)]);
    }

    /** PUT /targets/forecasts: save growth settings for some parents and recompute their forecasts */
    public function updateForecasts(UpdateParentForecastsRequest $request): JsonResponse
    {
        [$year, $month] = $request->yearMonth();
        $service = app(TargetForecastService::class);
        $service->save($request->client(), $request->user(), $request->marketplace(), $year, $month, $request->rows());

        return response()->json($service->editor($request->client(), $request->marketplace(), $year, $month) + ['canEdit' => true]);
    }

    /** GET /targets/summary: monthly target vs actual for every planned month of a year */
    public function summary(TargetSummaryRequest $request): JsonResponse
    {
        return response()->json($this->tracker()->summary($request->client(), $request->user(), $request->marketplace(), (int) $request->validated('year')));
    }
}
