<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Resourcing;

use App\Http\Requests\V1\Resourcing\PlanCopyRequest;
use App\Http\Requests\V1\Resourcing\PlanImportCommitRequest;
use App\Http\Requests\V1\Resourcing\PlanImportPreviewRequest;
use App\Http\Resources\V1\Resourcing\PlanLineCollection;
use App\Http\Resources\V1\Resourcing\PlanProjectResource;
use App\Models\Organization;
use App\Models\Project;
use App\Service\Resourcing\AllocationService;
use App\Service\Resourcing\PlanImportService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PlanImportController extends ResourcingController
{
    /**
     * Preview plan import
     *
     * Reads an export of the estimate sheet (a CSV file or text, or an XLSX file) and returns what an import would
     * add: one row per person or role with its hours per week, the member each name matches (matched, unmatched or
     * ambiguous with candidates), the weeks of the sheet, the problems found, and checks against the sheet's own totals
     * and layout (level error, warning or ok, with a code, the sheet row and a message). Nothing is saved.
     *
     * @throws AuthorizationException
     *
     * @operationId previewPlanImport
     */
    public function preview(Organization $organization, Project $project, PlanImportPreviewRequest $request, PlanImportService $planImportService): JsonResponse
    {
        $this->checkPermission($organization, 'resourcing:plan', $project);

        $firstWeek = $request->getFirstWeek() ?? $project->starts_on;
        $file = $request->getUploadedFile();
        $preview = $request->isSpreadsheet() && $file !== null
            ? $planImportService->parseSpreadsheet($organization, (string) $file->getRealPath(), $request->getDateFormat(), $firstWeek)
            : $planImportService->parse($organization, $request->getCsv(), $request->getDateFormat(), $firstWeek);

        return new JsonResponse(['data' => $preview]);
    }

    /**
     * Import plan
     *
     * Adds the checked rows of an import preview to the plan, in one transaction. Rows for a person who already has a
     * line go into that line: mode "add" (default) adds the hours, mode "replace" replaces the weeks of the line.
     * Role rows go into existing role lines with the same label, else into new role lines. An empty plan window is set
     * to cover the imported weeks. Returns all lines of the plan, and the project in "project".
     *
     * @throws AuthorizationException|ValidationException
     *
     * @operationId commitPlanImport
     */
    public function commit(Organization $organization, Project $project, PlanImportCommitRequest $request, PlanImportService $planImportService, AllocationService $allocationService): PlanLineCollection
    {
        $this->checkPermission($organization, 'resourcing:plan', $project);

        $planImportService->commit($project, $request->getLines(), $request->getMode());

        return $this->planResponse($organization, $project, $request, $allocationService);
    }

    /**
     * Copy plan from project
     *
     * Copies the lines of another project of the organization, moved so that its first planned week lands on
     * first_week (default: the start of this project). Lines for the same person, and role lines with the same label,
     * are merged like in an import. Returns all lines of the plan, and the project in "project".
     *
     * @throws AuthorizationException|ValidationException
     *
     * @operationId copyProjectPlan
     */
    public function copy(Organization $organization, Project $project, Project $source, PlanCopyRequest $request, PlanImportService $planImportService, AllocationService $allocationService): PlanLineCollection
    {
        $this->checkPermission($organization, 'resourcing:plan', $project);
        $this->checkProjectBelongsToOrganization($organization, $source);
        // The copy shows the plan of the source, so the user has to be able to see it
        $this->checkPermission($organization, 'resourcing:view:all');
        if (! $this->hasPermission($organization, 'projects:view:all')) {
            $visible = Project::query()
                ->whereKey($source->getKey())
                ->visibleByEmployee($this->user())
                ->exists();
            if (! $visible) {
                throw new AuthorizationException('Project is not visible');
            }
        }

        $planImportService->copyFrom(
            $project,
            $source,
            $request->getFirstWeek(),
            $request->getIncludeRoles(),
            $request->getScalePercent(),
            $request->getMode(),
        );

        return $this->planResponse($organization, $project, $request, $allocationService);
    }

    private function planResponse(Organization $organization, Project $project, Request $request, AllocationService $allocationService): PlanLineCollection
    {
        $project->refresh();

        return $this->lineCollection($organization, $project, $this->loadLines($project), $allocationService)
            ->additional(['project' => (new PlanProjectResource($project))->toArray($request)]);
    }
}
