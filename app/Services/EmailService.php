<?php

namespace App\Services;

use App\Mail\AnnouncementMail;
use App\Mail\OrderPaidMail;
use App\Mail\OtpMail;
use App\Mail\PasswordChangedMail;
use App\Mail\StoreReceiptMail;
use App\Mail\SupportTicketMail;
use App\Mail\TestMail;
use App\Mail\TicketReplyMail;
use App\Mail\WelcomeMail;
use App\Jobs\DeliverFarastEmail;
use App\Models\Announcement;
use App\Models\EmailLog;
use App\Models\Order;
use App\Models\SiteSetting;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

class EmailService
{
    public const TYPES = [
        'otp' => 'کد OTP',
        'welcome' => 'خوش‌آمدگویی',
        'order_paid' => 'تأیید پرداخت',
        'ticket_reply' => 'پاسخ تیکت',
        'ticket_created' => 'ثبت تیکت',
        'ticket_created_staff' => 'تیکت جدید (کارشناس)',
        'ticket_customer_reply' => 'پاسخ کاربر به تیکت',
        'ticket_closed' => 'بستن تیکت',
        'ticket_assigned' => 'ارجاع تیکت',
        'ticket_sla_warning' => 'هشدار SLA',
        'ticket_sla_breach' => 'نقض SLA',
        'password_changed' => 'تغییر رمز',
        'announcement' => 'اعلان عمومی',
        'test' => 'ایمیل آزمایشی',
    ];

    public function __construct(protected MailConfigService $mailConfig) {}

    public function isEnabled(string $type): bool
    {
        $global = filter_var(SiteSetting::read('email_enabled', true), FILTER_VALIDATE_BOOLEAN);
        if (! $global) {
            return false;
        }

        return filter_var(SiteSetting::read('email_'.$type.'_enabled', true), FILTER_VALIDATE_BOOLEAN);
    }

    public function sendOtp(string $email, string $code, ?User $user = null): void
    {
        if (! $this->isEnabled('otp')) {
            Log::info('farast.email.otp_skipped_disabled', ['email_hash' => $this->hash($email)]);

            throw new \RuntimeException('ارسال ایمیل کد تأیید در تنظیمات سایت غیرفعال است.');
        }

        $this->dispatch(
            type: 'otp',
            to: $email,
            user: $user,
            subject: 'کد تأیید ورود به فراست',
            mailable: new OtpMail($code),
            htmlView: 'emails.otp',
            viewData: ['code' => $code],
            meta: ['code_length' => strlen($code)],
        );

        if ($this->mailConfig->currentProvider() === 'log') {
            throw new \RuntimeException('ارسال واقعی ایمیل فعال نیست؛ حالت لاگ داخلی فقط برای آزمایش است.');
        }
    }

    public function sendWelcome(User $user): void
    {
        if (! $user->email || ! $this->isEnabled('welcome')) {
            return;
        }

        $data = [
            'name' => $user->name ?: 'کاربر',
            'mobile' => $user->mobile,
            'email' => $user->email,
            'editorUrl' => route('editor'),
        ];

        $this->dispatch(
            type: 'welcome',
            to: $user->email,
            user: $user,
            subject: 'خوش آمدید به فراست',
            mailable: new WelcomeMail(...$data),
            htmlView: 'emails.welcome',
            viewData: $data,
            idempotencyKey: 'welcome:user:'.$user->id,
        );
    }

    public function sendOrderPaid(User $user, Order $order): void
    {
        if (! $user->email || ! $this->isEnabled('order_paid')) {
            return;
        }

        if (($order->pricing_snapshot['kind'] ?? null) === 'store') {
            if (! $order->isPaid() || (int) $order->user_id !== (int) $user->id) {
                return;
            }

            $data = [
                'name' => $user->name ?: 'کاربر',
                'orderId' => (int) $order->id,
                'amountRials' => $order->total_rials,
                'paidAt' => $order->paid_at->timezone('Asia/Tehran')->format('Y-m-d H:i P'),
                'libraryUrl' => route('library'),
            ];
            $receipt = new StoreReceiptMail(...$data);
            $this->dispatch(
                type: 'order_paid',
                to: $user->email,
                user: $user,
                subject: $receipt->envelope()->subject,
                mailable: $receipt,
                htmlView: 'emails.store-receipt',
                viewData: $data,
                meta: ['order_id' => $order->id],
                idempotencyKey: 'order-paid:'.$order->id.':user:'.$user->id,
            );

            return;
        }

        $data = [
            'name' => $user->name ?: 'کاربر',
            'orderId' => $order->id,
            'amount' => $order->amount ?? null,
        ];

        try {
            $this->dispatch(
                type: 'order_paid',
                to: $user->email,
                user: $user,
                subject: 'تأیید پرداخت سفارش #'.$order->id,
                mailable: new OrderPaidMail($user, $order),
                htmlView: 'emails.order-paid',
                viewData: $data,
                meta: ['order_id' => $order->id],
                idempotencyKey: 'order-paid:'.$order->id.':user:'.$user->id,
            );
        } catch (Throwable $e) {
            Log::warning('farast.email.order_paid_failed', ['error' => $e->getMessage()]);
        }
    }

    public function sendTicketReply(User $user, Ticket $ticket, string $messageBody, ?string $eventIdentity = null): void
    {
        if (! $user->email || ! $this->isEnabled('ticket_reply')) {
            return;
        }

        $url = $this->ticketUrl($ticket, false);
        $status = $ticket->statusLabel();
        $code = $ticket->displayCode();

        $data = [
            'name' => $user->name ?: 'کاربر',
            'subject' => $ticket->subject,
            'status' => $status,
            'messageBody' => mb_substr($messageBody, 0, 800),
            'supportUrl' => $url,
            'ticketCode' => $code,
            'headline' => 'پاسخ جدید به تیکت پشتیبانی',
        ];

        $this->dispatch(
            type: 'ticket_reply',
            to: $user->email,
            user: $user,
            subject: 'پاسخ جدید به تیکت '.$code,
            mailable: new TicketReplyMail(
                name: $data['name'],
                subjectLine: $ticket->subject,
                status: $status,
                messageBody: $data['messageBody'],
                supportUrl: $url,
            ),
            htmlView: 'emails.ticket-reply',
            viewData: $data,
            meta: ['ticket_id' => $ticket->id, 'event_identity' => $eventIdentity],
            idempotencyKey: $eventIdentity ? 'ticket-reply:'.$ticket->id.':'.$eventIdentity.':user:'.$user->id : null,
        );
    }

    public function sendTicketReplyGuest(Ticket $ticket, string $messageBody, ?string $eventIdentity = null): void
    {
        $email = $ticket->guest_email;
        if (! $email || ! $this->isEnabled('ticket_reply')) {
            return;
        }

        $this->sendSupportMail(
            type: 'ticket_reply',
            to: $email,
            user: null,
            ticket: $ticket,
            headline: 'پاسخ جدید به تیکت پشتیبانی',
            body: mb_substr($messageBody, 0, 800),
            staffUrl: false,
            name: $ticket->guest_name ?: 'کاربر',
            idempotencyKey: $eventIdentity ? 'ticket-reply:'.$ticket->id.':'.$eventIdentity.':guest:'.$this->hash($email) : null,
        );
    }

    public function sendTicketCreated(User $user, Ticket $ticket): void
    {
        if (! $user->email || ! $this->isEnabled('ticket_created')) {
            return;
        }

        $this->sendSupportMail(
            type: 'ticket_created',
            to: $user->email,
            user: $user,
            ticket: $ticket,
            headline: 'تیکت شما ثبت شد',
            body: 'تیکت شما با موفقیت ثبت شد و کارشناسان ما به‌زودی پاسخ می‌دهند.',
            staffUrl: false,
            idempotencyKey: 'ticket-created:'.$ticket->id.':user:'.$user->id,
        );
    }

    public function sendTicketCreatedStaff(User $staff, Ticket $ticket): void
    {
        if (! $staff->email || ! $this->isEnabled('ticket_created_staff')) {
            return;
        }

        $this->sendSupportMail(
            type: 'ticket_created_staff',
            to: $staff->email,
            user: $staff,
            ticket: $ticket,
            headline: 'تیکت پشتیبانی جدید',
            body: 'از طرف '.$ticket->displayName()."\n\n".'موضوع: '.$ticket->subject,
            staffUrl: true,
            idempotencyKey: 'ticket-created-staff:'.$ticket->id.':staff:'.$staff->id,
        );
    }

    public function sendTicketCustomerReply(User $staff, Ticket $ticket, string $body, ?string $eventIdentity = null): void
    {
        if (! $staff->email || ! $this->isEnabled('ticket_customer_reply')) {
            return;
        }

        $this->sendSupportMail(
            type: 'ticket_customer_reply',
            to: $staff->email,
            user: $staff,
            ticket: $ticket,
            headline: 'پاسخ جدید کاربر',
            body: mb_substr($body, 0, 800),
            staffUrl: true,
            idempotencyKey: $eventIdentity ? 'ticket-customer-reply:'.$ticket->id.':'.$eventIdentity.':staff:'.$staff->id : null,
        );
    }

    public function sendTicketClosed(User $user, Ticket $ticket, ?string $eventIdentity = null): void
    {
        if (! $user->email || ! $this->isEnabled('ticket_closed')) {
            return;
        }

        $this->sendSupportMail(
            type: 'ticket_closed',
            to: $user->email,
            user: $user,
            ticket: $ticket,
            headline: 'تیکت بسته شد',
            body: 'تیکت شما بسته شد. در صورت نیاز می‌توانید تیکت جدیدی ثبت کنید.',
            staffUrl: false,
            idempotencyKey: $eventIdentity ? 'ticket-closed:'.$ticket->id.':'.$eventIdentity.':user:'.$user->id : null,
        );
    }

    public function sendTicketAssigned(User $agent, Ticket $ticket, ?string $eventIdentity = null): void
    {
        if (! $agent->email || ! $this->isEnabled('ticket_assigned')) {
            return;
        }

        $this->sendSupportMail(
            type: 'ticket_assigned',
            to: $agent->email,
            user: $agent,
            ticket: $ticket,
            headline: 'تیکت به شما ارجاع شد',
            body: 'موضوع: '.$ticket->subject,
            staffUrl: true,
            idempotencyKey: $eventIdentity ? 'ticket-assigned:'.$ticket->id.':'.$eventIdentity.':agent:'.$agent->id : null,
        );
    }

    public function sendTicketSlaAlert(
        User $staff,
        Ticket $ticket,
        string $headline,
        string $body,
        string $type = 'ticket_sla_warning',
        ?string $eventIdentity = null,
    ): ?bool {
        if (! $staff->email || ! in_array($type, ['ticket_sla_warning', 'ticket_sla_breach'], true) || ! $this->isEnabled($type)) {
            return null;
        }

        return $this->sendSupportMail(
            type: $type,
            to: $staff->email,
            user: $staff,
            ticket: $ticket,
            headline: $headline,
            body: $body,
            staffUrl: true,
            idempotencyKey: 'ticket-sla:'.$ticket->id.':'.$type.':'.($eventIdentity ?? 'updated:'.($ticket->updated_at?->format('U.u') ?? 'unknown')).':staff:'.$staff->id,
        );
    }

    public function sendSystemAnnouncement(User $user, Announcement $announcement): void
    {
        if (! $user->email || ! $this->isEnabled('announcement')) {
            return;
        }

        $subject = match ($announcement->type) {
            'danger' => 'اعلان مهم: '.$announcement->title,
            'warning' => 'هشدار: '.$announcement->title,
            default => 'اعلان فراست: '.$announcement->title,
        };

        $name = $user->name ?: 'کاربر';
        $link = $announcement->link_url ?: url('/announcements');

        $this->dispatch(
            type: 'announcement',
            to: $user->email,
            user: $user,
            subject: $subject,
            mailable: new AnnouncementMail(
                name: $name,
                title: $announcement->title,
                body: $announcement->body,
                type: $announcement->type,
                link: $link,
                subjectLine: $subject,
            ),
            htmlView: 'emails.announcement',
            viewData: [
                'name' => $name,
                'title' => $announcement->title,
                'body' => $announcement->body,
                'type' => $announcement->type,
                'link' => $link,
            ],
            meta: ['announcement_id' => $announcement->id],
            idempotencyKey: 'announcement:'.$announcement->id.':user:'.$user->id,
        );
    }

    public function sendPasswordChanged(User $user): void
    {
        if (! $user->email || ! $this->isEnabled('password_changed')) {
            return;
        }

        $data = [
            'name' => $user->name ?: 'کاربر',
            'loginUrl' => route('login'),
        ];

        $this->dispatch(
            type: 'password_changed',
            to: $user->email,
            user: $user,
            subject: 'رمز عبور حساب شما تغییر کرد',
            mailable: new PasswordChangedMail(...$data),
            htmlView: 'emails.password-changed',
            viewData: $data,
        );
    }

    public function sendTest(string $email): void
    {
        $this->dispatch(
            type: 'test',
            to: $email,
            user: null,
            subject: 'ایمیل آزمایشی فراست',
            mailable: new TestMail,
            htmlView: 'emails.test',
            viewData: [],
        );
    }

    protected function sendSupportMail(
        string $type,
        string $to,
        ?User $user,
        Ticket $ticket,
        string $headline,
        string $body,
        bool $staffUrl,
        ?string $name = null,
        ?string $idempotencyKey = null,
    ): bool {
        $url = $this->ticketUrl($ticket, $staffUrl);
        $status = $ticket->statusLabel();
        $code = $ticket->displayCode();
        $displayName = $name ?: ($user?->name ?: 'کاربر');
        $subject = $headline.' — '.$code;

        $data = [
            'headline' => $headline,
            'name' => $displayName,
            'subject' => $ticket->subject,
            'status' => $status,
            'messageBody' => $body,
            'supportUrl' => $url,
            'ticketCode' => $code,
        ];

        return $this->dispatch(
            type: $type,
            to: $to,
            user: $user,
            subject: $subject,
            mailable: new SupportTicketMail(
                headline: $headline,
                name: $displayName,
                subjectLine: $ticket->subject,
                status: $status,
                messageBody: $body,
                supportUrl: $url,
                ticketCode: $code,
                mailSubject: $subject,
            ),
            htmlView: 'emails.support-ticket',
            viewData: $data,
            meta: ['ticket_id' => $ticket->id, 'idempotency_key' => $idempotencyKey],
            idempotencyKey: $idempotencyKey,
        );
    }

    protected function ticketUrl(Ticket $ticket, bool $staff): string
    {
        try {
            return $staff
                ? route('admin.support.management', ['ticket' => $ticket->id])
                : route('support.show', $ticket);
        } catch (Throwable) {
            return url('/support');
        }
    }

    protected function dispatch(
        string $type,
        string $to,
        ?User $user,
        string $subject,
        \Illuminate\Mail\Mailable $mailable,
        string $htmlView,
        array $viewData = [],
        array $meta = [],
        ?string $idempotencyKey = null,
    ): bool {
        $this->mailConfig->apply();

        $provider = $this->mailConfig->currentProvider();
        $attributes = [
            'type' => $type,
            'to_email' => mb_strtolower(trim($to)),
            'user_id' => $user?->id,
            'subject' => $subject,
            'status' => 'queued',
            'queued_at' => now(),
            'meta' => array_merge($meta, ['provider' => $provider]),
        ];

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $key = mb_substr(trim($idempotencyKey), 0, 191);
            $log = EmailLog::firstOrCreate(
                ['idempotency_key' => $key],
                $attributes + ['idempotency_key' => $key],
            );

            // Existing queued/accepted events are already owned by the delivery pipeline.
            // A terminally failed log may be claimed once for an explicit retry; the
            // conditional update prevents concurrent duplicate dispatches.
            if (! $log->wasRecentlyCreated) {
                $claimed = EmailLog::query()
                    ->whereKey($log->id)
                    ->where('status', 'failed')
                    ->update([
                        'status' => 'queued',
                        'queued_at' => now(),
                        'error' => null,
                        'last_attempt_at' => null,
                        'sent_at' => null,
                        'accepted_at' => null,
                    ]);

                if ($claimed === 0) {
                    return true;
                }
            }
        } else {
            $log = EmailLog::create($attributes);
        }

        try {
            $forceSync = in_array($type, ['otp', 'test'], true)
                || config('queue.default') === 'sync'
                || filter_var(SiteSetting::read('email_sync', false), FILTER_VALIDATE_BOOLEAN);

            if ($forceSync) {
                DeliverFarastEmail::dispatchSync($log->id, $to, $mailable);
            } else {
                DeliverFarastEmail::dispatch($log->id, $to, $mailable)->onQueue('default');
            }
        } catch (Throwable $e) {
            $message = mb_substr($e->getMessage(), 0, 1000);
            $log->update([
                'status' => 'failed',
                'error' => $message,
                'last_attempt_at' => now(),
            ]);

            Log::error('farast.email.delivery_dispatch_failed', [
                'type' => $type,
                'email_hash' => $this->hash($to),
                'log_id' => $log->id,
                'error' => $message,
            ]);

            if ($type === 'test' || $type === 'otp') {
                throw new \RuntimeException($message, 0, $e);
            }

            return false;
        }

        return true;
    }

    protected function hash(string $email): string
    {
        return hash('sha256', mb_strtolower(trim($email)));
    }
}
