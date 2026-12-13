<?php

declare(strict_types=1);

namespace App\Notifications\Timesheet;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * Base for timesheet notifications. They show in the bell (database channel) and, when sendsMail() is true, also go out by email.
 * The data stored for the bell is the same for every kind: organization_id, kind, title, body and a path inside the app.
 */
abstract class TimesheetNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $organizationId,
    ) {}

    abstract public function kind(): string;

    abstract public function title(): string;

    abstract public function body(): string;

    /**
     * Path inside the app that the notification links to (example: /approvals)
     */
    abstract public function path(): string;

    abstract public function sendsMail(): bool;

    /**
     * @return array<int, string>
     */
    public function via(User $notifiable): array
    {
        return $this->sendsMail() ? ['database', 'mail'] : ['database'];
    }

    /**
     * @return array{organization_id: string, kind: string, title: string, body: string, path: string}
     */
    public function toArray(User $notifiable): array
    {
        return [
            'organization_id' => $this->organizationId,
            'kind' => $this->kind(),
            'title' => $this->title(),
            'body' => $this->body(),
            'path' => $this->path(),
        ];
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->title())
            ->greeting('Hi '.$notifiable->name.',')
            ->line($this->title())
            ->line($this->body())
            ->action($this->actionText(), URL::to($this->path()));
    }

    protected function actionText(): string
    {
        return 'Open timesheet';
    }
}
