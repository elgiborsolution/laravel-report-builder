<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Schedules;

use ElgiborSolution\AdvancedReports\Exceptions\AdvancedReportException;

/** A schedule run that cannot proceed (owner gone or lost access); recorded as failed. */
class ScheduleSkipped extends AdvancedReportException {}
