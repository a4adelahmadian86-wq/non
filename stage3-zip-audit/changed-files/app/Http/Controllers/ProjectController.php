<?php

namespace App\Http\Controllers;

use App\Models\FarastProject;
use App\Services\AuthorizationService;
use App\Services\CapabilityService;
use App\Services\ProjectBillingService;
use App\Services\ProjectInterviewService;
use App\Services\PricingService;
use App\Services\UserKnowledgeService;
use App\Services\ApplicationRegistry;
use App\Services\AuditEventService;
use Illuminate\Http\Request;

class ProjectController extends Controller
{
    public function create(ProjectInterviewService $interview, ProjectBillingService $billing, PricingService $pricing, AuthorizationService $authorization, CapabilityService $capabilities)
    {
        $userCapabilities = $capabilities->forUser(request()->user());
        abort_unless(
            $authorization->allows(request()->user(), 'projects.create')
                && $userCapabilities['active']
                && $userCapabilities['can_type'],
            403
        );
        $subscription = $billing->includedAllowance(request()->user(), 'manual');
        return view('projects.create', [
            'types' => $interview::TYPES,
            'templates' => $interview::TEMPLATES,
            'subscriber' => $subscription['subscriber'],
            'initialPrices' => $pricing->initialTypingPrices(),
        ]);
    }

    public function store(Request $request, ProjectInterviewService $interview, UserKnowledgeService $knowledge, ProjectBillingService $billing, ApplicationRegistry $applications, AuditEventService $audit, AuthorizationService $authorization, CapabilityService $capabilities)
    {
        $userCapabilities = $capabilities->forUser($request->user());
        abort_unless(
            $authorization->allows($request->user(), 'projects.create')
                && $userCapabilities['active']
                && $userCapabilities['can_type'],
            403
        );
        $data = $request->validate([
            'project_type' => ['required','string','in:typing,editing,article,book,resume,exam,contract,forms,report,research_document,presentation,design,poster_card,programming,other'],
            'template' => ['required','string','in:'.implode(',',array_keys($interview::TEMPLATES))],
            'workflow' => ['required','string','in:manual,voice,source_file'],
            'source_type' => ['nullable','string','in:printed,handwritten,mixed'],
            'language' => ['nullable','string','max:32'],
            'estimated_pages' => ['nullable','integer','min:1','max:100000'],
            'name' => ['nullable','string','max:255'],
            'special_requirements' => ['nullable','string','max:2000'],
        ]);

        abort_unless($applications->canStart($data['project_type']), 422, 'این نوع پروژه هنوز قابل اجرا نیست.');
        $gate = app(\App\Services\EditorAccessService::class)->projectGate($request->user(), (int) ($data['estimated_pages'] ?? 1));
        if (! $gate['allowed']) {
            return response()->json(['ok' => false, 'message' => $gate['message'], 'upgrade_url' => route('platform.billing')], 422);
        }
        $context = $interview->buildContext($data,$knowledge->snapshotForProject($request->user()));
        $project = FarastProject::create([
            'user_id'=>$request->user()->id,
            'name'=>($data['name'] ?? '') ?: 'پروژه تایپ جدید',
            'project_type'=>$context['project_type'],'workflow'=>$context['workflow'],'template_code'=>$context['template'],
            'status'=>'active','context'=>$context,
            'billing_state'=>['status'=>'estimated'],
            'output_state'=>['status'=>'locked','reason'=>'entitlement_pending'],
        ]);
        $estimatePages=(int)($context['estimated_pages'] ?? 1);
        $quote=$billing->applyQuote($project,$estimatePages);
        $audit->record('project.created', $request->user()->id, $project->id, 'project', $project->id, [
            'project_type' => $project->project_type,
            'application' => $project->context['application'] ?? null,
            'workflow' => $project->workflow,
            'required_capabilities' => $project->context['required_capabilities'] ?? [],
        ]);
        return response()->json([
            'ok'=>true,'project_id'=>$project->id,'next_url'=>route('editor',['project'=>$project->id]),
            'context'=>$project->fresh()->context,'quote'=>$quote['quote'],'entitlement'=>$quote['entitlement'],
        ]);
    }
}
