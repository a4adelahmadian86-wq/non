<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\FarastCharge;
use App\Models\FarastRefund;
use App\Models\FarastProject;
use App\Models\FarastDocument;
use App\Models\FarastDocumentVersion;
use App\Models\Payment;
use App\Models\StoreDownload;
use App\Models\StoreCourseEnrollment;
use App\Models\StoreCourseLessonProgress;
use App\Models\StoreLibraryItem;
use App\Models\WalletTransaction;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\TypingDocument;
use App\Models\User;
use App\Services\AdminConsoleService;
use App\Services\AuthorizationService;
use App\Services\AuditLogService;
use App\Services\StoreCourseProgressService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class CrmController extends Controller
{
    private function authorizeCustomer(AdminConsoleService $console, Request $request, int $customerId): User
    {
        $console->authorizeAction($request->user(), 'users', $customerId);

        return User::query()->findOrFail($customerId);
    }

    public function customers(Request $request, AdminConsoleService $console)
    {
        $console->authorizeAction($request->user(), 'users');

        $query = User::query()
            ->withCount(['orders', 'tickets', 'documents'])
            ->addSelect([
                'paid_revenue_rials' => DB::table('payments')
                    ->join('orders as paid_orders', 'paid_orders.id', '=', 'payments.order_id')
                    ->whereColumn('paid_orders.user_id', 'users.id')
                    ->where('payments.status', 'paid')
                    ->whereNotNull('payments.paid_at')
                    ->selectRaw('COALESCE(SUM(payments.amount_rials), 0)'),
                'usage_charges_count' => DB::table('farast_charges')
                    ->whereColumn('farast_charges.actor_id', 'users.id')
                    ->selectRaw('COUNT(*)'),
                'usage_refunds_count' => DB::table('farast_refunds')
                    ->whereColumn('farast_refunds.actor_id', 'users.id')
                    ->selectRaw('COUNT(*)'),
            ])
            ->latest('users.created_at');

        $visibleIds = $console->visibleUserIds($request->user());
        if ($visibleIds !== null) {
            $query->whereIn('users.id', $visibleIds);
        }

        if ($request->filled('q')) {
            $term = trim((string) $request->query('q'));
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', '%'.$term.'%')
                    ->orWhere('email', 'like', '%'.$term.'%')
                    ->orWhere('mobile', 'like', '%'.$term.'%');
            });
        }

        if ($request->filled('role')) {
            $query->where('role', $request->query('role'));
        }

        if ($request->query('customer_status') === 'blocked') {
            $query->where('is_blocked', true);
        } elseif ($request->query('customer_status') === 'active') {
            $query->where('is_blocked', false);
        }

        $perPage = min(max($request->integer('per_page', 25), 1), 100);
        $filters = [
            'q' => $request->query('q'),
            'role' => $request->query('role'),
            'customer_status' => $request->query('customer_status'),
        ];

        if (! $request->expectsJson()) {
            return view('admin.crm.customers', [
                'customers' => $query->paginate($perPage)->withQueryString(),
                'filters' => $filters,
            ]);
        }

        return response()->json([
            'data' => $query->paginate($perPage),
            'filters' => $filters,
        ]);
    }

    public function show(Request $request, int $customer, AdminConsoleService $console, StoreCourseProgressService $courseProgress)
    {
        $user = $this->authorizeCustomer($console, $request, $customer);

        $user->loadCount(['orders', 'tickets', 'documents']);
        $paidRevenueRials = Payment::query()
            ->whereHas('order', fn ($query) => $query->where('user_id', $user->id))
            ->where('status', 'paid')
            ->whereNotNull('paid_at')
            ->sum('amount_rials');

        $orders = Order::query()->with('storeItems')
            ->where('user_id', $user->id)->latest()->limit(30)->get()
            ->map(fn (Order $order) => [
                'type' => 'order',
                'id' => $order->id,
                'title' => $order->isDeposit() ? 'سفارش پیش‌پرداخت تایپ' : 'سفارش',
                'status' => $order->status,
                'amount_rials' => $order->total_rials,
                'created_at' => $order->created_at,
                'items' => $order->storeItems->pluck('title_snapshot')->values(),
            ]);

        $tickets = Ticket::query()->where('user_id', $user->id)->latest()->limit(30)->get()
            ->map(fn (Ticket $ticket) => [
                'type' => 'ticket',
                'id' => $ticket->id,
                'title' => $ticket->subject,
                'status' => $ticket->status,
                'priority' => $ticket->priority,
                'created_at' => $ticket->created_at,
            ]);

        $documents = TypingDocument::query()->where('user_id', $user->id)->whereNull('farast_document_id')->latest()->limit(30)->get()
            ->map(fn (TypingDocument $document) => [
                'type' => 'typing_document',
                'id' => $document->id,
                'title' => $document->title,
                'status' => $document->status,
                'page_count' => $document->page_count,
                'created_at' => $document->created_at,
            ]);

        $payments = Payment::query()->whereHas('order', fn ($query) => $query->where('user_id', $user->id))
            ->latest()->limit(30)->get()->map(fn (Payment $payment) => [
                'type' => 'payment',
                'id' => $payment->id,
                'order_id' => $payment->order_id,
                'title' => 'پرداخت سفارش',
                'status' => $payment->status,
                'gateway' => $payment->gateway,
                'amount_rials' => $payment->amount_rials,
                'created_at' => $payment->created_at,
            ]);

        // Usage billing is a separate ledger from order payments. Keep each
        // amount paired with its currency instead of folding unlike currencies.
        $usageCharges = FarastCharge::query()
            ->where('actor_id', $user->id)
            ->latest()
            ->limit(30)
            ->get()
            ->map(fn (FarastCharge $charge) => [
                'type' => 'usage_charge',
                'id' => $charge->id,
                'charge_id' => $charge->charge_id,
                'invoice_id' => $charge->invoice_id,
                'order_id' => $charge->order_id,
                'title' => 'مصرف '.$charge->capability,
                'capability' => $charge->capability,
                'status' => $charge->status,
                'quantity' => $charge->quantity,
                'unit' => $charge->unit,
                'currency' => $charge->currency,
                'amount' => (int) $charge->total,
                'created_at' => $charge->created_at,
            ]);

        $usageRefunds = FarastRefund::query()
            ->where('actor_id', $user->id)
            ->latest()
            ->limit(30)
            ->get()
            ->map(fn (FarastRefund $refund) => [
                'type' => 'usage_refund',
                'id' => $refund->id,
                'charge_id' => $refund->charge_id,
                'title' => 'بازپرداخت اعتبار FARAST',
                'status' => $refund->status,
                'currency' => $refund->currency,
                'amount' => (int) $refund->amount,
                'reason' => $refund->reason,
                'created_at' => $refund->created_at,
            ]);

        $usageChargedByCurrency = FarastCharge::query()
            ->where('actor_id', $user->id)
            ->whereIn('status', ['charged', 'refunded'])
            ->select('currency')
            ->selectRaw('COALESCE(SUM(total), 0) as total')
            ->groupBy('currency')
            ->pluck('total', 'currency')
            ->all();

        $usageRefundedByCurrency = FarastRefund::query()
            ->where('actor_id', $user->id)
            ->where('status', 'completed')
            ->select('currency')
            ->selectRaw('COALESCE(SUM(amount), 0) as total')
            ->groupBy('currency')
            ->pluck('total', 'currency')
            ->all();

        $usageFinancialsByCurrency = [];
        foreach (array_unique(array_merge(array_keys($usageChargedByCurrency), array_keys($usageRefundedByCurrency))) as $currency) {
            $charged = (int) ($usageChargedByCurrency[$currency] ?? 0);
            $refunded = (int) ($usageRefundedByCurrency[$currency] ?? 0);
            $usageFinancialsByCurrency[$currency] = [
                'charged_total' => $charged,
                'refunded_total' => $refunded,
                'net_total' => $charged - $refunded,
            ];
        }

        $libraryItems = StoreLibraryItem::query()->with('product')->where('user_id', $user->id)
            ->latest()->limit(30)->get()->map(fn (StoreLibraryItem $item) => [
                'type' => 'store_entitlement',
                'id' => $item->id,
                'title' => $item->product?->title ?? 'دسترسی به فایل',
                'status' => $item->revoked_at ? 'revoked' : 'active',
                'order_id' => $item->order_id,
                'granted_at' => $item->granted_at,
                'created_at' => $item->created_at,
            ]);

        $projects = FarastProject::query()
            ->withCount([
                'documents',
                'typingDocuments' => fn ($query) => $query->whereNull('farast_document_id'),
            ])
            ->where('user_id', $user->id)
            ->latest('updated_at')
            ->limit(30)
            ->get()
            ->map(fn (FarastProject $project) => [
                'type' => 'farast_project',
                'id' => $project->id,
                'title' => $project->name,
                'status' => $project->status,
                'project_type' => $project->project_type,
                'documents_count' => (int) $project->documents_count,
                'standalone_typing_documents_count' => (int) $project->typing_documents_count,
                'estimated_price_rials' => (int) $project->estimated_price_rials,
                'paid_rials' => (int) $project->paid_rials,
                'created_at' => $project->created_at,
                'updated_at' => $project->updated_at,
            ]);

        $farastDocuments = FarastDocument::query()
            ->with('project:id,name')
            ->withCount('versions')
            ->where('user_id', $user->id)
            ->latest('updated_at')
            ->limit(30)
            ->get()
            ->map(fn (FarastDocument $document) => [
                'type' => 'farast_document',
                'id' => $document->id,
                'title' => $document->title,
                'status' => $document->status,
                'project_id' => $document->project_id,
                'project_name' => $document->project?->name,
                'revision' => (int) $document->revision,
                'versions_count' => (int) $document->versions_count,
                'last_saved_at' => $document->last_saved_at,
                'created_at' => $document->created_at,
                'updated_at' => $document->updated_at,
            ]);

        $downloads = StoreDownload::query()->with(['file', 'libraryItem.product'])
            ->where('user_id', $user->id)->latest()->limit(30)->get()
            ->map(fn (StoreDownload $download) => [
                'type' => 'store_download',
                'id' => $download->id,
                'title' => $download->libraryItem?->product?->title ?? $download->file?->original_name ?? 'دریافت فایل',
                'download_count' => $download->download_count,
                'expires_at' => $download->expires_at,
                'created_at' => $download->created_at,
            ]);

        $documentVersions = FarastDocumentVersion::query()
            ->whereHas('document', fn ($query) => $query->where('user_id', $user->id))
            ->with(['document:id,title,project_id', 'user:id,name'])
            ->latest()
            ->limit(50)
            ->get()
            ->map(fn (FarastDocumentVersion $version) => [
                'type' => 'farast_document_version',
                'id' => $version->id,
                'document_id' => $version->document_id,
                'document_title' => $version->document?->title,
                'project_id' => $version->document?->project_id,
                'label' => $version->label,
                'editor_name' => $version->user?->name,
                'created_at' => $version->created_at,
            ]);

        $courseEnrollments = StoreCourseEnrollment::query()
            ->with(['product:id,title', 'libraryItem:id,revoked_at', 'course.sections.lessons', 'progress'])
            ->where('user_id', $user->id)
            ->latest()
            ->limit(30)
            ->get()
            ->map(function (StoreCourseEnrollment $enrollment) use ($courseProgress) {
                $progress = $courseProgress->summarize($enrollment);

                return [
                    'type' => 'course_enrollment',
                    'id' => $enrollment->id,
                    'title' => $enrollment->product?->title ?? 'دوره آموزشی',
                    'status' => $enrollment->libraryItem?->revoked_at
                        ? 'revoked'
                        : ($enrollment->expires_at && $enrollment->expires_at->lte(now())
                            ? 'expired'
                            : ($enrollment->completed_at ? 'completed' : 'active')),
                    'completed_lessons_count' => $progress['completed'],
                    'published_lessons_count' => $progress['total'],
                    'progress_percent' => $progress['progress_percent'],
                    'last_lesson_id' => $enrollment->last_lesson_id,
                    'starts_at' => $enrollment->starts_at,
                    'expires_at' => $enrollment->expires_at,
                    'completed_at' => $enrollment->completed_at,
                    'created_at' => $enrollment->created_at,
                ];
            });

        $ticketMessages = collect();
        if (app(AuthorizationService::class)->allows($request->user(), 'support.manage')) {
            $ticketMessages = TicketMessage::query()
                ->whereHas('ticket', fn ($query) => $query->where('user_id', $user->id))
                ->where(fn ($query) => $query->where('is_internal', false)->orWhereNull('is_internal'))
                ->with(['ticket:id,ticket_code,subject', 'user:id,name'])
                ->latest()
                ->limit(100)
                ->get()
                ->map(fn (TicketMessage $message) => [
                    'type' => 'ticket_message',
                    'id' => $message->id,
                    'ticket_id' => $message->ticket_id,
                    'ticket_code' => $message->ticket?->ticket_code,
                    'title' => $message->ticket?->subject ?? 'مکاتبه پشتیبانی',
                    'body' => mb_substr((string) $message->body, 0, 500),
                    'sender_type' => $message->is_staff ? 'staff' : ($message->user_id ? 'customer' : 'guest'),
                    'sender_name' => $message->user?->name,
                    'attachment_count' => count((array) $message->attachments),
                    'created_at' => $message->created_at,
                ]);
        }

        $wallet = $user->wallet()->first();
        $walletTransactions = $wallet
            ? WalletTransaction::query()->where('wallet_id', $wallet->id)->latest()->limit(30)->get()
                ->map(fn (WalletTransaction $transaction) => [
                    'type' => 'wallet_transaction',
                    'id' => $transaction->id,
                    'title' => $transaction->description ?: 'تراکنش کیف پول',
                    'status' => $transaction->type,
                    'amount_rials' => $transaction->amount_rials,
                    'balance_after_rials' => $transaction->balance_after,
                    'reference_type' => $transaction->reference_type,
                    'reference_id' => $transaction->reference_id,
                    'created_at' => $transaction->created_at,
                ])
            : collect();

        $timeline = $orders->concat($tickets)->concat($documents)->concat($payments)->concat($usageCharges)->concat($usageRefunds)->concat($walletTransactions)->concat($libraryItems)->concat($downloads)->concat($projects)->concat($farastDocuments)->concat($documentVersions)->concat($courseEnrollments)->concat($ticketMessages)
            ->sortByDesc(fn (array $event) => $event['created_at']?->getTimestamp() ?? 0)
            ->take(60)->values();

        $notes = DB::table('crm_customer_notes')
            ->leftJoin('users as authors', 'authors.id', '=', 'crm_customer_notes.author_id')
            ->where('crm_customer_notes.user_id', $user->id)
            ->orderByDesc('crm_customer_notes.created_at')
            ->limit(100)
            ->get([
                'crm_customer_notes.id', 'crm_customer_notes.note', 'crm_customer_notes.visibility',
                'crm_customer_notes.created_at', 'authors.name as author_name',
            ]);

        $followUps = DB::table('crm_follow_up_tasks')
            ->leftJoin('users as assignees', 'assignees.id', '=', 'crm_follow_up_tasks.assigned_to')
            ->where('crm_follow_up_tasks.customer_id', $user->id)
            ->orderByRaw("CASE WHEN crm_follow_up_tasks.status = 'open' THEN 0 ELSE 1 END")
            ->orderBy('crm_follow_up_tasks.due_at')
            ->get([
                'crm_follow_up_tasks.id', 'crm_follow_up_tasks.title', 'crm_follow_up_tasks.description',
                'crm_follow_up_tasks.status', 'crm_follow_up_tasks.priority', 'crm_follow_up_tasks.due_at',
                'crm_follow_up_tasks.completed_at', 'assignees.name as assignee_name',
            ]);

        $payload = [
            'customer' => $user->only(['id', 'name', 'email', 'mobile', 'role', 'is_verified', 'is_blocked', 'created_at', 'organization_id']),
            'metrics' => [
                'orders_count' => $user->orders_count,
                'tickets_count' => $user->tickets_count,
                'typing_documents_count' => $user->documents_count,
                'store_library_items_count' => StoreLibraryItem::query()->where('user_id', $user->id)->count(),
                'store_downloads_count' => StoreDownload::query()->where('user_id', $user->id)->count(),
                'projects_count' => FarastProject::query()->where('user_id', $user->id)->count(),
                'farast_documents_count' => FarastDocument::query()->where('user_id', $user->id)->count(),
                'farast_document_versions_count' => FarastDocumentVersion::query()
                    ->whereHas('document', fn ($query) => $query->where('user_id', $user->id))
                    ->count(),
                'standalone_typing_documents_count' => TypingDocument::query()
                    ->where('user_id', $user->id)->whereNull('farast_document_id')->count(),
                'course_enrollments_count' => StoreCourseEnrollment::query()->where('user_id', $user->id)->count(),
                'completed_course_enrollments_count' => StoreCourseEnrollment::query()->where('user_id', $user->id)->whereNotNull('completed_at')->count(),
                'completed_course_lessons_count' => StoreCourseLessonProgress::query()
                    ->whereNotNull('completed_at')
                    ->whereHas('enrollment', fn ($query) => $query->where('user_id', $user->id))
                    ->count(),
                'payments_count' => Payment::query()->whereHas('order', fn ($query) => $query->where('user_id', $user->id))->count(),
                'usage_charges_count' => FarastCharge::query()->where('actor_id', $user->id)->count(),
                'usage_refunds_count' => FarastRefund::query()->where('actor_id', $user->id)->count(),
                'usage_financials_by_currency' => $usageFinancialsByCurrency,
                'wallet_transactions_count' => $wallet ? WalletTransaction::query()->where('wallet_id', $wallet->id)->count() : 0,
                'paid_revenue_rials' => (int) $paidRevenueRials,
            ],
            'timeline' => $timeline,
            'notes' => $notes,
            'follow_ups' => $followUps,
        ];

        if (! $request->expectsJson()) {
            return view('admin.crm.customer-show', ['payload' => $payload]);
        }

        return response()->json($payload);
    }

    public function storeNote(Request $request, int $customer, AdminConsoleService $console)
    {
        $user = $this->authorizeCustomer($console, $request, $customer);
        $data = $request->validate([
            'note' => 'required|string|min:2|max:5000',
            'visibility' => 'sometimes|in:internal',
        ]);

        $id = DB::table('crm_customer_notes')->insertGetId([
            'user_id' => $user->id,
            'author_id' => $request->user()->id,
            'note' => trim($data['note']),
            'visibility' => 'internal',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(AuditLogService::class)->record($request->user()->id, 'crm.customer.note.created', $request->ip(), [
            'customer_id' => $user->id,
            'note_id' => $id,
        ]);

        if (! $request->expectsJson()) {
            return back()->with('status', 'یادداشت داخلی برای پرونده مشتری ثبت شد.');
        }

        return response()->json(['ok' => true, 'id' => $id], 201);
    }

    public function storeFollowUp(Request $request, int $customer, AdminConsoleService $console)
    {
        $user = $this->authorizeCustomer($console, $request, $customer);
        $data = $request->validate([
            'title' => 'required|string|max:180',
            'description' => 'nullable|string|max:4000',
            'assigned_to' => 'nullable|integer|exists:users,id',
            'priority' => 'sometimes|in:low,normal,high',
            'due_at' => 'nullable|date',
        ]);

        if (! empty($data['assigned_to'])) {
            $console->authorizeAction($request->user(), 'users', (int) $data['assigned_to']);
        }

        $id = DB::table('crm_follow_up_tasks')->insertGetId([
            'customer_id' => $user->id,
            'assigned_to' => $data['assigned_to'] ?? $request->user()->id,
            'created_by' => $request->user()->id,
            'title' => trim($data['title']),
            'description' => $data['description'] ?? null,
            'status' => 'open',
            'priority' => $data['priority'] ?? 'normal',
            'due_at' => isset($data['due_at']) ? Carbon::parse($data['due_at']) : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(AuditLogService::class)->record($request->user()->id, 'crm.follow_up.created', $request->ip(), [
            'customer_id' => $user->id,
            'task_id' => $id,
        ]);

        if (! $request->expectsJson()) {
            return back()->with('status', 'پیگیری جدید برای مشتری ثبت شد.');
        }

        return response()->json(['ok' => true, 'id' => $id], 201);
    }


    public function followUps(Request $request, AdminConsoleService $console)
    {
        $console->authorizeAction($request->user(), 'users');
        $request->validate([
            'status' => 'nullable|in:open,completed,cancelled',
            'priority' => 'nullable|in:low,normal,high',
            'assigned_to' => 'nullable|integer|min:1',
            'customer_id' => 'nullable|integer|min:1',
            'overdue' => 'nullable|boolean',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        $visibleIds = $console->visibleUserIds($request->user());

        $query = DB::table('crm_follow_up_tasks')
            ->join('users as customers', 'customers.id', '=', 'crm_follow_up_tasks.customer_id')
            ->leftJoin('users as assignees', 'assignees.id', '=', 'crm_follow_up_tasks.assigned_to');

        if ($visibleIds !== null) {
            $query->whereIn('crm_follow_up_tasks.customer_id', $visibleIds);
        }
        if ($request->filled('status')) {
            $query->where('crm_follow_up_tasks.status', $request->query('status'));
        }
        if ($request->filled('priority')) {
            $query->where('crm_follow_up_tasks.priority', $request->query('priority'));
        }
        if ($request->filled('assigned_to')) {
            $assignedTo = $request->integer('assigned_to');
            $console->authorizeAction($request->user(), 'users', $assignedTo);
            $query->where('crm_follow_up_tasks.assigned_to', $assignedTo);
        }
        if ($request->boolean('overdue')) {
            $query->where('crm_follow_up_tasks.status', 'open')
                ->whereNotNull('crm_follow_up_tasks.due_at')
                ->where('crm_follow_up_tasks.due_at', '<', now());
        }
        if ($request->filled('customer_id')) {
            $customerId = $request->integer('customer_id');
            $console->authorizeAction($request->user(), 'users', $customerId);
            $query->where('crm_follow_up_tasks.customer_id', $customerId);
        }

        $query->orderByRaw("CASE WHEN crm_follow_up_tasks.status = 'open' THEN 0 ELSE 1 END")
            ->orderBy('crm_follow_up_tasks.due_at');

        $page = $query->paginate(min(max($request->integer('per_page', 25), 1), 100), [
            'crm_follow_up_tasks.id', 'crm_follow_up_tasks.customer_id', 'customers.name as customer_name',
            'crm_follow_up_tasks.assigned_to', 'assignees.name as assignee_name',
            'crm_follow_up_tasks.title', 'crm_follow_up_tasks.description', 'crm_follow_up_tasks.status',
            'crm_follow_up_tasks.priority', 'crm_follow_up_tasks.due_at', 'crm_follow_up_tasks.completed_at',
            'crm_follow_up_tasks.created_at',
        ])->withQueryString();

        if (! $request->expectsJson()) {
            return view('admin.crm.followups', [
                'tasks' => $page,
                'filters' => [
                    'status' => $request->query('status'),
                    'priority' => $request->query('priority'),
                    'overdue' => $request->boolean('overdue'),
                    'customer_id' => $request->query('customer_id'),
                ],
            ]);
        }

        return response()->json(['data' => $page]);
    }

    public function updateFollowUp(Request $request, int $customer, int $task, AdminConsoleService $console)
    {
        $user = $this->authorizeCustomer($console, $request, $customer);
        $data = $request->validate(['status' => 'required|in:open,completed,cancelled']);

        $followUp = DB::table('crm_follow_up_tasks')
            ->where('id', $task)->where('customer_id', $user->id)->first();

        abort_unless($followUp, 404);

        DB::table('crm_follow_up_tasks')->where('id', $task)->update([
            'status' => $data['status'],
            'completed_at' => $data['status'] === 'completed' ? now() : null,
            'updated_at' => now(),
        ]);

        app(AuditLogService::class)->record($request->user()->id, 'crm.follow_up.updated', $request->ip(), [
            'customer_id' => $user->id,
            'task_id' => $task,
            'status' => $data['status'],
        ]);

        if (! $request->expectsJson()) {
            return back()->with('status', 'وضعیت پیگیری به‌روزرسانی شد.');
        }

        return response()->json(['ok' => true]);
    }
}
