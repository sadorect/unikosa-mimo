<?php

use App\Jobs\ExpireLoanPublications;
use App\Jobs\ProcessLoanLifecycle;
use App\Jobs\SendBirthdayReminders;
use App\Jobs\SendBlogDigest;
use App\Jobs\SendDuesReminders;
use App\Jobs\SendEventDigest;
use App\Jobs\SendLoanReminders;
use Illuminate\Support\Facades\Schedule;

Schedule::job(new SendBirthdayReminders)->dailyAt('08:00')->name('birthday-reminders');
// Weekly, not daily: a daily run emailed the same week's events every morning.
Schedule::job(new SendEventDigest)->weekly()->mondays()->at('07:00')->name('event-digest');
// PAUSED 2026-11-29 at the owner's request: no dues reminders (email or in-app)
// go out while this is commented out. Uncomment to resume.
// Schedule::job(new SendDuesReminders)->monthlyOn(1, '09:00')->name('dues-reminders');
Schedule::job(new \App\Jobs\SendCoordinatorDigest)->weekly()->mondays()->at('08:30')->name('coordinator-digest');
Schedule::job(new SendBlogDigest)->weekly()->mondays()->at('08:00')->name('blog-digest');
// Reminders first, then the lifecycle pass: a borrower should never receive
// "due in 1 day" and "you are overdue" from the same morning.
Schedule::job(new SendLoanReminders)->dailyAt('09:00')->name('loan-reminders');
Schedule::job(new ProcessLoanLifecycle)->dailyAt('09:15')->name('loan-lifecycle');
Schedule::job(new ExpireLoanPublications)->dailyAt('03:30')->name('loan-publication-expiry');
Schedule::command('sanctum:prune-expired --hours=24')->daily()->at('03:45')->name('prune-api-tokens');
Schedule::command('model:prune', ['--model' => [\App\Models\SearchLog::class, \App\Models\LoginCode::class]])->daily()->at('03:15')->name('prune-search-logs');
Schedule::command('badges:sync')->dailyAt('00:40')->name('badges-sync');
Schedule::command('blog:prune-orphan-images')->daily()->at('03:50')->name('prune-orphan-blog-images');
// Annual dues: adds each new year's charge on 1 January and catches new approvals and set changes.
Schedule::command('dues:sync')->dailyAt('00:20')->name('dues-sync');
Schedule::command('elections:close-expired')->everyFiveMinutes()->name('close-expired-elections');

// Member email journeys and the monthly update. Both do nothing until switched on
// in the admin panel (Email journeys page).
Schedule::job(new \App\Jobs\SendEmailJourneys)->dailyAt('10:00')->name('email-journeys');
Schedule::job(new \App\Jobs\SendMonthlyUpdate)->weeklyOn(2, '09:00')->when(fn () => now()->day <= 7)->name('monthly-update');
Schedule::command('mail:process-bounces')->everyFifteenMinutes()->withoutOverlapping()->name('process-mail-bounces');
