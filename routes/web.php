<?php

use App\Http\Controllers\AccountStatusController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\BusinessController;
use App\Http\Controllers\CampaignController;
use App\Http\Controllers\CandidateController;
use App\Http\Controllers\CaptchaController;
use App\Http\Controllers\ChapterController;
use App\Http\Controllers\ClaimProfileController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DataExportController;
use App\Http\Controllers\DirectoryController;
use App\Http\Controllers\EmailLinkController;
use App\Http\Controllers\InviteController;
use App\Http\Controllers\ElectionController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\FinancialReportController;
use App\Http\Controllers\ForumController;
use App\Http\Controllers\LoanController;
use App\Http\Controllers\LoanDocumentController;
use App\Http\Controllers\LoanRepaymentController;
use App\Http\Controllers\LoanStatementController;
use App\Http\Controllers\LoanGuarantorController;
use App\Http\Controllers\GalleryController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\JobApplicationCvController;
use App\Http\Controllers\JobController;
use App\Http\Controllers\LegalController;
use App\Http\Controllers\PwaController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\MessageController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SecurityController;
use App\Http\Controllers\SetController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\TransparencyController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return inertia('Welcome', [
        'stats' => [
            'members'  => \App\Models\User::where('status', 'approved')->count(),
            'chapters' => \App\Models\Chapter::count(),
            'sets'     => \App\Models\Set::count(),
            'events'   => \App\Models\Event::count(),
        ],
    ]);
});

// Sign in with a one-time code sent by email (no password). Rules: App\Services\LoginCodes.
Route::middleware('guest')->prefix('login/code')->name('login-code.')->group(function () {
    Route::get('/', [\App\Http\Controllers\Auth\LoginCodeController::class, 'show'])->name('show');
    Route::post('/', [\App\Http\Controllers\Auth\LoginCodeController::class, 'send'])
        ->middleware(['throttle:login-code-send', \App\Http\Middleware\VerifyCaptcha::class])->name('send');
    Route::post('/verify', [\App\Http\Controllers\Auth\LoginCodeController::class, 'verify'])
        ->middleware('throttle:login-code-verify')->name('verify');
    Route::post('/restart', [\App\Http\Controllers\Auth\LoginCodeController::class, 'reset'])
        ->middleware('throttle:20,1')->name('restart');
});

Route::get('/claim-profile', [ClaimProfileController::class, 'show'])->name('claim-profile.show');
Route::post('/claim-profile/verify', [ClaimProfileController::class, 'verifyOtp'])
    ->middleware('throttle:5,1')
    ->name('claim-profile.verify');

// Links inside emails. Signed: the signature is the only key, so no sign-in is needed.
Route::get('/email/unsubscribe/{user}/{category}', [EmailLinkController::class, 'showUnsubscribe'])
    ->middleware('signed')->name('email.unsubscribe');
Route::post('/email/unsubscribe/{user}/{category}', [EmailLinkController::class, 'unsubscribe'])
    ->middleware(['signed', 'throttle:30,1'])->name('email.unsubscribe.confirm');
Route::get('/email/go/{log}', [EmailLinkController::class, 'click'])
    ->middleware('signed')->name('email.click');

// A member's personal invite link.
Route::get('/join/{code}', [InviteController::class, 'join'])->middleware('throttle:30,1')->name('invite.join');

Route::get('/transparency', [TransparencyController::class, 'index'])->name('transparency.index');
Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('sitemap');
Route::get('/manifest.webmanifest', [PwaController::class, 'manifest'])->name('manifest');
Route::get('/sw.js', [PwaController::class, 'serviceWorker'])->name('pwa.sw');
Route::get('/offline', [PwaController::class, 'offline'])->name('pwa.offline');

Route::get('/captcha', [CaptchaController::class, 'generate'])
    ->middleware('throttle:30,1')
    ->name('captcha.generate');

Route::middleware('module:blog')->group(function () {
    Route::get('/blog', [BlogController::class, 'index'])->name('blog.index');
    // 'create' must not be read as a post slug: the member write-a-post page lives at /blog/create.
    Route::get('/blog/{post:slug}', [BlogController::class, 'show'])->where('post', '^(?!create$).+')->name('blog.show');
});

Route::middleware(['auth'])->group(function () {
    // Super admin "Sign in as". Stop sits here, outside the admin panel, so the
    // member being viewed can always get the admin back to their own account.
    Route::post('/impersonate/stop', [ImpersonationController::class, 'stop'])->name('impersonate.stop');
    Route::post('/impersonate/{user}', [ImpersonationController::class, 'start'])->name('impersonate.start');

    Route::get('/account/pending', [AccountStatusController::class, 'pending'])->name('account.pending');
    // Fortify asks for the password again before any two-factor change, so the
    // page asks first rather than failing on the first button.
    Route::get('/account/security', [SecurityController::class, 'show'])
        ->middleware('password.confirm')
        ->name('account.security');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::put('/profile/privacy', [ProfileController::class, 'updatePrivacy'])->name('profile.privacy.update');
    Route::put('/profile/services', [ProfileController::class, 'updateServices'])->name('profile.services.update');
    Route::get('/profile/export', [DataExportController::class, 'index'])->name('profile.export');
    Route::get('/profile/export/download', [DataExportController::class, 'exportMyData'])->name('profile.export.download');
});

Route::middleware(['auth', 'verified', 'approved'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/directory', [DirectoryController::class, 'index'])->name('directory');
    Route::get('/recruiters', [\App\Http\Controllers\RecruiterController::class, 'index'])->name('recruiters');
    Route::get('/members/{user}', [MemberController::class, 'show'])->name('members.show');
    Route::post('/members/{user}/approve', [\App\Http\Controllers\MemberReviewController::class, 'approve'])->name('members.review.approve');
    Route::post('/members/{user}/reject', [\App\Http\Controllers\MemberReviewController::class, 'reject'])->name('members.review.reject');

    Route::get('/messages', [MessageController::class, 'index'])->name('messages.index');
    Route::get('/messages/{user}', [MessageController::class, 'show'])->name('messages.show');
    Route::post('/messages/{user}', [MessageController::class, 'store'])->name('messages.store');

    Route::middleware('module:events')->group(function () {
        Route::get('/events', [EventController::class, 'index'])->name('events.index');

        Route::middleware('permission:manage events')->group(function () {
            Route::get('/events/create', [EventController::class, 'create'])->name('events.create');
            Route::post('/events', [EventController::class, 'store'])->name('events.store');
            Route::get('/events/mine', [EventController::class, 'mine'])->name('events.mine');
            Route::get('/events/{event}/edit', [EventController::class, 'edit'])->name('events.edit');
            Route::put('/events/{event}', [EventController::class, 'update'])->name('events.update');
        });

        Route::get('/events/{event}', [EventController::class, 'show'])->name('events.show');
        Route::post('/events/{event}/rsvp', [EventController::class, 'rsvp'])->name('events.rsvp');
        Route::post('/events/{event}/ticket', [EventController::class, 'purchaseTicket'])->name('events.ticket');
    });

    Route::middleware('module:elections')->group(function () {
        Route::get('/elections', [ElectionController::class, 'index'])->name('elections.index');
        Route::get('/elections/{election}', [ElectionController::class, 'show'])->name('elections.show');
        Route::get('/elections/{election}/results', [ElectionController::class, 'results'])->name('elections.results');

        Route::post('/elections/{election}/positions/{position}/nominate', [CandidateController::class, 'store'])->name('elections.nominate');
        Route::delete('/elections/candidates/{candidate}', [CandidateController::class, 'withdraw'])->name('elections.candidates.withdraw');

        Route::post('/elections/{election}/vote', [ElectionController::class, 'vote'])
            ->middleware('throttle:10,1')
            ->name('elections.vote');
    });

    Route::middleware('module:loans')->group(function () {
        Route::get('/loans', [LoanController::class, 'index'])->name('loans.index');
        // Static segments before the wildcard, or /loans/apply binds as a loan.
        Route::get('/loans/apply', [LoanController::class, 'create'])->name('loans.create');
        Route::get('/loans/terms', [LoanController::class, 'terms'])->name('loans.terms');
        Route::post('/loans', [LoanController::class, 'store'])->name('loans.store');
        Route::get('/loans/{loan}', [LoanController::class, 'show'])->name('loans.show');
        Route::patch('/loans/{loan}', [LoanController::class, 'update'])->name('loans.update');
        Route::delete('/loans/{loan}', [LoanController::class, 'withdraw'])->name('loans.withdraw');

        // Requests addressed to me, as opposed to loans of my own.
        Route::get('/guarantorships', [LoanGuarantorController::class, 'index'])->name('loans.guarantorships');
        Route::post('/guarantorships/{guarantor}/accept', [LoanGuarantorController::class, 'accept'])->name('loans.guarantorships.accept');
        Route::post('/guarantorships/{guarantor}/decline', [LoanGuarantorController::class, 'decline'])->name('loans.guarantorships.decline');

        Route::get('/loans/{loan}/guarantors/candidates', [LoanGuarantorController::class, 'candidates'])->name('loans.guarantors.candidates');
        Route::post('/loans/{loan}/guarantors', [LoanGuarantorController::class, 'store'])->name('loans.guarantors.store');
        Route::delete('/loans/{loan}/guarantors/{guarantor}', [LoanGuarantorController::class, 'destroy'])->name('loans.guarantors.destroy');

        // Private-disk documents, streamed only to people entitled to the loan.
        Route::post('/loans/{loan}/repayments', [LoanRepaymentController::class, 'store'])->name('loans.repayments.store');
        Route::get('/loans/{loan}/statement', LoanStatementController::class)->name('loans.statement');

        Route::get('/loans/{loan}/proof/disbursement', [LoanDocumentController::class, 'disbursementProof'])->name('loans.proof.disbursement');
        Route::get('/loans/{loan}/proof/repayment/{repayment}', [LoanDocumentController::class, 'repaymentProof'])->name('loans.proof.repayment');
    });

    Route::middleware('module:forum')->group(function () {
        Route::get('/forum', [ForumController::class, 'index'])->name('forum.index');
        Route::get('/forum/create', [ForumController::class, 'create'])->name('forum.create');
        Route::post('/forum', [ForumController::class, 'store'])->name('forum.store');
        Route::get('/forum/{post}', [ForumController::class, 'show'])->name('forum.show');
        Route::post('/forum/{post}/reply', [ForumController::class, 'storeReply'])->name('forum.reply');
        Route::get('/forum/group/{group:slug}', [ForumController::class, 'group'])->name('forum.group');
    });

    Route::middleware('module:blog')->group(function () {
        Route::get('/blog/create', [BlogController::class, 'create'])->name('blog.create');
        Route::post('/blog', [BlogController::class, 'store'])->name('blog.store');
        Route::post('/blog/images', [BlogController::class, 'image'])->middleware('throttle:40,1')->name('blog.images');
    });

    Route::middleware('module:job_board')->group(function () {
        Route::get('/jobs', [JobController::class, 'index'])->name('jobs.index');
        Route::get('/jobs/create', [JobController::class, 'create'])->name('jobs.create');
        Route::post('/jobs', [JobController::class, 'store'])->name('jobs.store');
        Route::get('/jobs/{job}', [JobController::class, 'show'])->name('jobs.show');
        Route::post('/jobs/{job}/apply', [JobController::class, 'apply'])->name('jobs.apply');
        Route::get('/jobs/{job}/applications', [JobController::class, 'applications'])->name('jobs.applications');
        Route::get('/jobs/{job}/applications/{application}/cv', JobApplicationCvController::class)->name('jobs.applications.cv');
    });

    Route::middleware('module:business_directory')->group(function () {
        Route::get('/business', [BusinessController::class, 'index'])->name('business.index');
        Route::get('/business/create', [BusinessController::class, 'create'])->name('business.create');
        Route::post('/business', [BusinessController::class, 'store'])->name('business.store');
        Route::get('/business/{business}', [BusinessController::class, 'show'])->name('business.show');
    });

    Route::middleware('module:gallery')->group(function () {
        Route::get('/gallery', [GalleryController::class, 'index'])->name('gallery.index');
        Route::get('/gallery/{album}', [GalleryController::class, 'show'])->name('gallery.show');
        Route::post('/gallery', [GalleryController::class, 'store'])->name('gallery.store');
        Route::post('/gallery/{album}/upload', [GalleryController::class, 'uploadMedia'])->name('gallery.upload');
    });

    Route::get('/campaigns', [CampaignController::class, 'index'])->name('campaigns.index');
    Route::get('/campaigns/{campaign}', [CampaignController::class, 'show'])->name('campaigns.show');

    Route::get('/sets', [SetController::class, 'index'])->name('sets.index');
    Route::get('/sets/{set}', [SetController::class, 'show'])->name('sets.show');
    Route::post('/sets/{set}/remind/{member}', [SetController::class, 'remind'])->middleware('throttle:20,1')->name('sets.remind');

    Route::get('/chapters', [ChapterController::class, 'index'])->name('chapters.index');
    Route::get('/chapters/{chapter}', [ChapterController::class, 'show'])->name('chapters.show');

    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'markAsRead'])->name('notifications.read');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead'])->name('notifications.read-all');

    Route::get('/payments/history', [PaymentController::class, 'history'])->name('payments.history');
    Route::get('/payments/dues', [PaymentController::class, 'dues'])->name('payments.dues.index');
    Route::get('/payments/dues/{due}', [PaymentController::class, 'showDue'])->name('payments.dues.show');
    Route::get('/payments/{payment}/receipt', [PaymentController::class, 'receipt'])->name('payments.receipt');
    Route::post('/payments/due/{due}', [PaymentController::class, 'payDue'])->name('payments.due');
    Route::post('/payments/campaign/{campaign}', [PaymentController::class, 'payCampaign'])->name('payments.campaign');
    Route::get('/payments/success', [PaymentController::class, 'success'])->name('payments.success');
    Route::get('/payments/cancel', [PaymentController::class, 'cancel'])->name('payments.cancel');
    Route::post('/payments/verify/paystack', [PaymentController::class, 'verifyPaystack'])->name('payments.verify.paystack');
});

Route::middleware(['auth', 'verified', 'approved'])->get('/search', [SearchController::class, 'global'])->name('search.global');

Route::get('/privacy-policy', [LegalController::class, 'privacy'])->name('legal.privacy');
Route::get('/terms-of-service', [LegalController::class, 'terms'])->name('legal.terms');
Route::get('/contact', [ContactController::class, 'show'])->name('legal.contact');
Route::post('/contact', [ContactController::class, 'store'])
    ->middleware(['throttle:5,1', \App\Http\Middleware\VerifyCaptcha::class])
    ->name('contact.store');

Route::middleware(['auth', 'verified', 'admin.2fa'])->group(function () {
    Route::middleware('permission:view financial reports')->group(function () {
        Route::get('/admin/financial-reports', [FinancialReportController::class, 'index'])->name('admin.reports.index');
        Route::get('/admin/financial-reports/summary', [FinancialReportController::class, 'summary'])->name('admin.reports.summary');
        Route::get('/admin/financial-reports/export', [FinancialReportController::class, 'export'])->name('admin.reports.export');
    });

    Route::middleware('permission:manage members')->group(function () {
        Route::get('/admin/export-users', [DataExportController::class, 'adminExportUsers'])->name('admin.export.users');
    });
});

// --- AppDash SSO handoff (dashboard.sadorect.com) --- do not edit by hand ---
Route::get('/_dash/sso', \App\Http\Controllers\DashboardSsoController::class)
    ->middleware('throttle:10,1')
    ->name('dashboard.sso');
