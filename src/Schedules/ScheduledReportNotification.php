<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Schedules;

use ElgiborSolution\AdvancedReports\Models\ReportExport;
use ElgiborSolution\AdvancedReports\Models\ReportSchedule;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

/** Default delivery: mails the stored export as an attachment. */
class ScheduledReportNotification extends Notification
{
    public function __construct(
        public ReportSchedule $schedule,
        public ReportExport $export,
    ) {}

    /** @return array<int,string> */
    public function via(object $notifiable): array
    {
        return (array) config('advanced-reports.schedules.channels', ['mail']);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject("Scheduled report: {$this->schedule->name}")
            ->line("Your scheduled report \"{$this->schedule->name}\" is attached.");

        if ($this->export->file_path && Storage::disk($this->export->disk)->exists($this->export->file_path)) {
            $mail->attachData(Storage::disk($this->export->disk)->get($this->export->file_path), basename($this->export->file_path));
        }

        return $mail;
    }
}
