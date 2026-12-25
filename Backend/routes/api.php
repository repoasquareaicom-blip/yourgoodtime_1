<?php

use App\Http\Controllers\PersonalizedMusicController;
use App\Http\Controllers\AdminContactQueryController;
use App\Http\Controllers\AdminCustomerEmailController;
use App\Http\Controllers\AdminPromotionsController;
use App\Http\Controllers\ChatbotController;
use App\Http\Controllers\ContactQueryController;
use App\Http\Controllers\AdminChatbotController;
use App\Http\Controllers\AstrologyController;
use App\Http\Controllers\AdminDashboardController;
use App\Http\Controllers\AdminStatisticsController;
use App\Http\Controllers\AdminWebsiteTrafficController;
use App\Http\Controllers\AdminAppointmentController;
use App\Http\Controllers\AdminAuthController;
use App\Http\Controllers\AstrologerAppointmentController;
use App\Http\Controllers\AdminPaymentMethodSettingController;
use App\Http\Controllers\AdminPaymentTransactionController;
use App\Http\Controllers\AdminGalleryVideoController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\FutureAccessController;
use App\Http\Controllers\FutureVideoManualPaymentController;
use App\Http\Controllers\GalleryVideoController;
use App\Http\Controllers\MusicController;
use App\Http\Controllers\MusicAnalyticsController;
use App\Http\Controllers\AdminMusicController;
use App\Http\Controllers\AdminMusicImportController;
use App\Http\Controllers\InternalMailController;
use App\Http\Controllers\MyAccountPredictionController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PredictionFeedbackController;
use App\Http\Controllers\PredictionController;
use App\Http\Controllers\PredictionProductController;
use App\Http\Controllers\ProtectedVideoController;
use App\Http\Controllers\TempleRemedyController;
use App\Http\Controllers\WebsiteTrafficController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AdminPredictionExcelValidationController;
use App\Http\Controllers\AdminRagaRecommendationController;
use App\Http\Controllers\AshtakavargaResearchController;

Route::post('/contact-queries', [ContactQueryController::class, 'store'])->middleware('throttle:8,1');
Route::post('/analytics/withdraw', [\App\Http\Controllers\AnalyticsController::class, 'withdraw'])->middleware('throttle:30,1,analytics-withdraw');
Route::post('/website-traffic/page-view', [WebsiteTrafficController::class, 'store']);

Route::get('/health', function () {
    return response()->json([
        'success' => true,
        'application' => 'Your Good Time API',
        'version' => '1.0.0',
        'status' => 'UP',
    ]);
});

Route::post('/research/ashtakavarga', [AshtakavargaResearchController::class, 'show'])->middleware('throttle:10,1');
Route::get('/astrology/places', [AstrologyController::class, 'places']);
Route::post('/astrology/sessions', [AstrologyController::class, 'startSession']);
Route::post('/astrology/places/select', [AstrologyController::class, 'selectPlace']);
Route::post('/predictions/past', [PredictionController::class, 'past']);
Route::post('/predictions/past/prepare', [PredictionController::class, 'preparePastPrediction']);
Route::post('/predictions/result', [PredictionController::class, 'result']);
Route::get('/predictions/session-status', [PredictionController::class, 'sessionStatus']);
Route::get('/predictions/{id}/result', [PredictionController::class, 'storedResult']);
Route::post('/predictions/{predictionRequest}/feedback', [PredictionFeedbackController::class, 'store']);
Route::post('/video/playback-url', [ProtectedVideoController::class, 'playbackUrl'])->middleware('auth:sanctum');
Route::get('/video/stream', [ProtectedVideoController::class, 'stream']);
Route::get('/prediction-products/future/active', [PredictionProductController::class, 'activeFuture']);
Route::get('/payment-method-settings/future-video', [FutureVideoManualPaymentController::class, 'paymentSettings']);
Route::get('/payment-method-settings/future-video/qr-download', [FutureVideoManualPaymentController::class, 'downloadQr']);
Route::get('/gallery/videos', [GalleryVideoController::class, 'index']);
Route::prefix('music')->group(function (): void {
    Route::prefix('personalized')->middleware('throttle:'.config('music.requests_per_minute').',1,public-music')->group(function (): void {
        Route::get('/questions', [PersonalizedMusicController::class, 'questions']);
        Route::post('/horoscope', [PersonalizedMusicController::class, 'horoscope']);
        Route::post('/question', [PersonalizedMusicController::class, 'question']);
    });
    Route::post('/rasi-view', [MusicAnalyticsController::class, 'record']);
    Route::get('/config', [MusicController::class, 'config']);
    Route::get('/rasis', [MusicController::class, 'rasis']);
    Route::get('/rasis/{rasiCode}', [MusicController::class, 'showRasi']);
    Route::get('/rasis/{rasiCode}/songs', [MusicController::class, 'songs']);
    Route::get('/directors', [MusicController::class, 'directors']);
    Route::get('/banner-messages', [MusicController::class, 'bannerMessages']);
});
Route::post('/gallery/videos/{galleryVideo}/view', [GalleryVideoController::class, 'view']);
Route::post('/gallery/videos/{galleryVideo}/like', [GalleryVideoController::class, 'like']);
Route::get('/astrologer-appointments/config', [AstrologerAppointmentController::class, 'config']);
Route::get('/temple-remedies/config', [TempleRemedyController::class, 'config']);
Route::get('/predictions/future-access', [FutureAccessController::class, 'show'])->middleware('auth:sanctum');
Route::get('/astrologer-appointments', [AstrologerAppointmentController::class, 'index'])->middleware('auth:sanctum');
Route::post('/astrologer-appointments', [AstrologerAppointmentController::class, 'store'])->middleware(['auth:sanctum', 'analytics.purchase:appointment-qr']);
Route::post('/astrologer-appointments/{appointment}/manual-payment', [AstrologerAppointmentController::class, 'uploadManualPayment'])->middleware(['auth:sanctum', 'analytics.purchase:appointment-qr']);
Route::post('/astrologer-appointments/{appointment}/cancel', [AstrologerAppointmentController::class, 'cancel'])->middleware('auth:sanctum');
Route::post('/payments/future-prediction/order', [PaymentController::class, 'createFutureOrder'])->middleware(['auth:sanctum', 'analytics.purchase:gateway,transaction_id']);
Route::get('/payments/future-prediction/manual-qr/status', [FutureVideoManualPaymentController::class, 'status'])->middleware('auth:sanctum');
Route::post('/payments/future-prediction/manual-qr/begin', [FutureVideoManualPaymentController::class, 'begin'])->middleware(['auth:sanctum', 'analytics.purchase:future-qr']);
Route::post('/payments/future-prediction/manual-qr', [FutureVideoManualPaymentController::class, 'store'])->middleware(['auth:sanctum', 'analytics.purchase:future-qr']);
Route::post('/payments/temple-remedy/order', [PaymentController::class, 'createTempleRemedyOrder'])->middleware(['auth:sanctum', 'analytics.purchase:gateway,transaction_id']);
Route::post('/payments/astrologer-appointment/order', [PaymentController::class, 'createAppointmentOrder'])->middleware(['auth:sanctum', 'analytics.purchase:gateway,transaction_id']);
Route::post('/payments/razorpay/verify', [PaymentController::class, 'verify'])->middleware('auth:sanctum');
Route::post('/payments/razorpay/checkout-activity', [PaymentController::class, 'checkoutActivity'])->middleware('auth:sanctum');
Route::post('/webhooks/razorpay', [PaymentController::class, 'webhook']);
Route::post('/auth/send-otp', [AuthController::class, 'sendOtp']);
Route::post('/auth/login', [AuthController::class, 'login']);
Route::post('/auth/validate-otp', [AuthController::class, 'validateOtp'])->middleware('throttle:user-otp-verify');
Route::post('/auth/verify-otp', [AuthController::class, 'verifyOtp'])->middleware('throttle:user-otp-verify');
Route::get('/auth/me', [AuthController::class, 'me'])->middleware('auth:sanctum');
Route::get('/auth/profile', [AuthController::class, 'profile'])->middleware('auth:sanctum');
Route::put('/auth/profile', [AuthController::class, 'updateProfile'])->middleware('auth:sanctum');
Route::post('/auth/logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');
Route::get('/my-account/predictions', [MyAccountPredictionController::class, 'index'])->middleware('auth:sanctum');
Route::get('/temple-remedies', [TempleRemedyController::class, 'index'])->middleware('auth:sanctum');
Route::post('/temple-remedies', [TempleRemedyController::class, 'store'])->middleware(['auth:sanctum', 'analytics.purchase:remedy-qr']);
Route::post('/temple-remedies/{templeRemedy}/cancel-payment', [TempleRemedyController::class, 'cancelPayment'])->middleware('auth:sanctum');
Route::get('/temple-remedies/{templeRemedy}/file', [TempleRemedyController::class, 'file'])->middleware('auth:sanctum');
Route::post('/temple-remedies/{templeRemedy}/feedback', [TempleRemedyController::class, 'feedback'])->middleware('auth:sanctum');

Route::prefix('admin')
    ->group(function (): void {
        Route::post('/auth/send-otp', [AdminAuthController::class, 'sendOtp'])->middleware('throttle:admin-otp-send');
        Route::post('/auth/verify-otp', [AdminAuthController::class, 'verifyOtp'])->middleware('throttle:admin-otp-verify');
        Route::post('/auth/set-pin', [AdminAuthController::class, 'setPin'])->middleware('throttle:admin-pin-setup');
        Route::post('/auth/login', [AdminAuthController::class, 'login'])->middleware('throttle:20,1,admin-pin-login');

        Route::get('/payment-transactions/{transaction}/refresh-status', [AdminPaymentTransactionController::class, 'refreshPaymentStatus'])
            ->whereNumber('transaction')->middleware(['auth:sanctum-read-only', 'admin']);

        Route::middleware(['auth:sanctum', 'admin'])->group(function (): void {
            Route::get('/auth/me', [AdminAuthController::class, 'me']);
            Route::post('/auth/logout', [AdminAuthController::class, 'logout']);
            Route::get('/overview', [AdminDashboardController::class, 'overview']);
            Route::get('/statistics', [AdminStatisticsController::class, 'index']);
            Route::get('/website-traffic', [AdminWebsiteTrafficController::class, 'index']);
            Route::get('/users', [AdminDashboardController::class, 'users']);
            Route::get('/users/recent', [AdminStatisticsController::class, 'recentUsers']);
            Route::get('/promotions/birthdays', [AdminPromotionsController::class, 'birthdays']);
            Route::get('/users/{user}/email', [AdminCustomerEmailController::class, 'options']);
            Route::post('/users/{user}/email', [AdminCustomerEmailController::class, 'send'])->middleware('throttle:15,1,admin-customer-email');
            Route::get('/customer-email/options', [AdminCustomerEmailController::class, 'options']);
            Route::post('/customer-email/send', [AdminCustomerEmailController::class, 'sendExternal'])->middleware('throttle:15,1,admin-customer-email');
            Route::get('/customer-email/sent', [AdminCustomerEmailController::class, 'history']);
            Route::get('/customer-email/sent/{messageId}', [AdminCustomerEmailController::class, 'show'])->whereNumber('messageId');
            Route::post('/customer-email-templates', [AdminCustomerEmailController::class, 'storeTemplate']);
            Route::put('/customer-email-templates/{templateId}', [AdminCustomerEmailController::class, 'updateTemplate'])->whereNumber('templateId');
            Route::get('/payment-transactions', [AdminPaymentTransactionController::class, 'index']);
            Route::get('/payment-transactions/recent', [AdminPaymentTransactionController::class, 'recent']);
            Route::get('/payment-transactions/{transaction}', [AdminPaymentTransactionController::class, 'show'])->whereNumber('transaction');
            Route::get('/users/{user}/account', [MyAccountPredictionController::class, 'adminShow']);
            Route::get('/users/{user}/account/prediction', [MyAccountPredictionController::class, 'adminPrediction']);
            Route::post('/users/{user}/account/playback-url', [MyAccountPredictionController::class, 'adminPlaybackUrl']);
            Route::get('/feedback', [AdminDashboardController::class, 'feedback']);
            Route::get('/contact-queries', [AdminContactQueryController::class, 'index']);
            Route::get('/contact-queries/{contactQuery}', [AdminContactQueryController::class, 'show']);
            Route::get('/contact-queries/{contactQuery}/attachment', [AdminContactQueryController::class, 'attachment']);
            Route::patch('/contact-queries/{contactQuery}/review', [AdminContactQueryController::class, 'markReviewed']);
            Route::get('/prediction-requests', [AdminDashboardController::class, 'predictionRequests']);
            Route::get('/manual-prediction-requests/users', [FutureVideoManualPaymentController::class, 'adminUsers']);
            Route::get('/manual-prediction-requests/users/{user}', [FutureVideoManualPaymentController::class, 'adminOptions']);
            Route::post('/manual-prediction-requests', [FutureVideoManualPaymentController::class, 'adminCreate']);
            Route::get('/prediction-requests/{predictionRequest}', [AdminDashboardController::class, 'predictionRequest']);
            Route::get('/prediction-requests/{predictionRequest}/details', [AdminDashboardController::class, 'predictionRequestDetails']);
            Route::post('/prediction-requests/{predictionRequest}/playback-url', [ProtectedVideoController::class, 'adminRequestPlaybackUrl']);
            Route::get('/prediction-requests/{predictionRequest}/inspect', [AdminDashboardController::class, 'inspectPredictionRequest']);
            Route::post('/prediction-requests/{predictionRequest}/retry-past', [AdminDashboardController::class, 'retryPastPrediction']);
            Route::post('/prediction-requests/{predictionRequest}/regenerate-past', [AdminDashboardController::class, 'regeneratePastPrediction']);
            Route::get('/prediction-regeneration-settings', [AdminDashboardController::class, 'predictionRegenerationSettings']);
            Route::post('/prediction-regeneration-settings/{predictionType}/mark', [AdminDashboardController::class, 'markPredictionRegeneration']);
            Route::get('/appointments', [AdminAppointmentController::class, 'index']);
            Route::get('/appointments/available-slots', [AdminAppointmentController::class, 'availableSlots']);
            Route::get('/appointments/month-slots', [AdminAppointmentController::class, 'monthSlots']);
            Route::get('/appointments/slots', [AdminAppointmentController::class, 'slots']);
            Route::post('/appointments/{appointment}/confirm-slot', [AdminAppointmentController::class, 'confirmSlot']);
            Route::get('/appointments/{appointment}/preferred-slot-availability', [AdminAppointmentController::class, 'preferredSlotAvailability']);
            Route::get('/appointments/{appointment}', [AdminAppointmentController::class, 'show']);
            Route::get('/appointments/{appointment}/manual-payment-file', [AdminAppointmentController::class, 'manualPaymentFile']);
            Route::patch('/appointments/{appointment}', [AdminAppointmentController::class, 'update']);
            Route::get('/temple-remedies', [AdminDashboardController::class, 'templeRemedies']);
            Route::get('/temple-remedies/{templeRemedy}/astrology', [AdminDashboardController::class, 'templeRemedyAstrology']);
            Route::get('/temple-remedies/{templeRemedy}/manual-payment-file', [AdminDashboardController::class, 'templeRemedyManualPaymentFile']);
            Route::patch('/temple-remedies/{templeRemedy}', [AdminDashboardController::class, 'updateTempleRemedy']);
            Route::get('/payment-method-settings', [AdminPaymentMethodSettingController::class, 'index']);
            Route::put('/payment-method-settings/{serviceType}', [AdminPaymentMethodSettingController::class, 'update']);
            Route::post('/payment-method-settings/{serviceType}', [AdminPaymentMethodSettingController::class, 'update']);
            Route::get('/gallery-videos', [AdminGalleryVideoController::class, 'index']);
            Route::post('/gallery-videos/upload-chunk', [AdminGalleryVideoController::class, 'uploadChunk']);
            Route::post('/gallery-videos/finalize-upload', [AdminGalleryVideoController::class, 'finalizeUpload']);
            Route::post('/gallery-videos', [AdminGalleryVideoController::class, 'store']);
            Route::get('/gallery-videos/{galleryVideo}', [AdminGalleryVideoController::class, 'show']);
            Route::post('/gallery-videos/{galleryVideo}', [AdminGalleryVideoController::class, 'update']);
            Route::patch('/gallery-videos/{galleryVideo}', [AdminGalleryVideoController::class, 'update']);
            Route::patch('/gallery-videos/{galleryVideo}/visibility', [AdminGalleryVideoController::class, 'visibility']);
            Route::delete('/gallery-videos/{galleryVideo}', [AdminGalleryVideoController::class, 'destroy']);
            Route::get('/future-video-manual-payments', [FutureVideoManualPaymentController::class, 'adminIndex']);
            Route::get('/future-video-manual-payments/{payment}', [FutureVideoManualPaymentController::class, 'adminShow']);
            Route::get('/future-video-manual-payments/{payment}/proof', [FutureVideoManualPaymentController::class, 'adminProof']);
            Route::post('/future-video-manual-payments/{payment}/verify', [FutureVideoManualPaymentController::class, 'adminVerify']);
            Route::post('/future-video-manual-payments/{payment}/retry', [FutureVideoManualPaymentController::class, 'adminRetry']);
            Route::post('/future-video-manual-payments/{payment}/reject', [FutureVideoManualPaymentController::class, 'adminReject']);
            Route::get('/chatbot/settings', [AdminChatbotController::class, 'settings']);
            Route::put('/chatbot/settings', [AdminChatbotController::class, 'updateSettings']);
            Route::delete('/chatbot/openai-cache', [AdminChatbotController::class, 'clearOpenAiCache']);
            Route::get('/chatbot/faqs', [AdminChatbotController::class, 'faqs']);
            Route::post('/chatbot/faqs', [AdminChatbotController::class, 'storeFaq']);
            Route::put('/chatbot/faqs/{id}', [AdminChatbotController::class, 'updateFaq']);
            Route::delete('/chatbot/faqs/{id}', [AdminChatbotController::class, 'destroyFaq']);
            Route::get('/chatbot/topics', [AdminChatbotController::class, 'topics']);
            Route::post('/chatbot/topics', [AdminChatbotController::class, 'storeTopic']);
            Route::put('/chatbot/topics/{id}', [AdminChatbotController::class, 'updateTopic']);
            Route::delete('/chatbot/topics/{id}', [AdminChatbotController::class, 'destroyTopic']);
            Route::get('/chatbot/intents', [AdminChatbotController::class, 'intents']);
            Route::post('/chatbot/intents', [AdminChatbotController::class, 'storeIntent']);
            Route::put('/chatbot/intents/{id}', [AdminChatbotController::class, 'updateIntent']);
            Route::delete('/chatbot/intents/{id}', [AdminChatbotController::class, 'destroyIntent']);
            Route::post(
                '/prediction-excel-validator/validate',
                [AdminPredictionExcelValidationController::class, 'validateExcel']
            );

            Route::prefix('raga-recommendations')->group(function (): void {
                Route::get('/config', [AdminRagaRecommendationController::class, 'config']);
                Route::get('/questions', [AdminRagaRecommendationController::class, 'questions']);
                Route::get('/question-context', [AdminRagaRecommendationController::class, 'questionContext']);
                Route::post('/dasha-bhukti', [AdminRagaRecommendationController::class, 'dashaBhukti']);
                Route::post('/question', [AdminRagaRecommendationController::class, 'questionRecommendation']);
                Route::post('/horoscope', [AdminRagaRecommendationController::class, 'horoscope']);
                Route::post('/horoscope-question', [AdminRagaRecommendationController::class, 'horoscopeQuestion']);
                Route::get('/history', [AdminRagaRecommendationController::class, 'history']);
                Route::get('/history/{id}', [AdminRagaRecommendationController::class, 'showHistory'])->whereNumber('id');
                Route::post('/history/{id}/load-bhukti', [AdminRagaRecommendationController::class, 'loadBhukti'])->whereNumber('id');
                Route::post('/history/{id}/load-complete-timeline', [AdminRagaRecommendationController::class, 'loadCompleteTimeline'])->whereNumber('id');
                Route::post('/history/{id}/recalculate', [AdminRagaRecommendationController::class, 'recalculateHistory'])->whereNumber('id');
                Route::get('/recommendation-history', [AdminRagaRecommendationController::class, 'recommendationHistory']);
                Route::get('/recommendation-history/{id}', [AdminRagaRecommendationController::class, 'showRecommendationHistory'])->whereNumber('id');
                Route::get('/recommendation-history/{id}/validate', [AdminRagaRecommendationController::class, 'validateRecommendation'])->whereNumber('id');
                Route::post('/recommendation-history/{id}/retest', [AdminRagaRecommendationController::class, 'retestRecommendation'])->whereNumber('id');
                Route::get('/api-history', [AdminRagaRecommendationController::class, 'apiHistory']);
                Route::get('/api-history/{id}/payload', [AdminRagaRecommendationController::class, 'apiPayload'])->whereNumber('id');
                Route::get('/analytics-summary', [AdminRagaRecommendationController::class, 'analyticsSummary']);
            });

            Route::prefix('music')->group(function (): void {
                Route::get('/recommendation-analytics', [MusicAnalyticsController::class, 'recommendations']);
                Route::get('/analytics', [MusicAnalyticsController::class, 'index']);
                Route::get('/dashboard', [AdminMusicController::class, 'dashboard']);
                Route::get('/filters', [AdminMusicController::class, 'filters']);
                Route::get('/songs', [AdminMusicController::class, 'songs']);
                Route::get('/songs/{song}', [AdminMusicController::class, 'showSong'])->whereNumber('song');
                Route::put('/songs/{song}', [AdminMusicController::class, 'updateSong'])->whereNumber('song');

                Route::get('/rasis', [AdminMusicController::class, 'rasis']);
                Route::put('/rasis/{rasi}', [AdminMusicController::class, 'updateRasi'])->whereNumber('rasi');

                Route::get('/ragas', [AdminMusicController::class, 'ragas']);
                Route::post('/ragas', [AdminMusicController::class, 'storeRaga']);
                Route::put('/ragas/{raga}', [AdminMusicController::class, 'updateRaga'])->whereNumber('raga');

                Route::get('/directors', [AdminMusicController::class, 'directors']);
                Route::post('/directors', [AdminMusicController::class, 'storeDirector']);
                Route::put('/directors/{director}', [AdminMusicController::class, 'updateDirector'])->whereNumber('director');

                Route::get('/imports/history', [AdminMusicImportController::class, 'history']);
                Route::get('/imports/history/{upload}', [AdminMusicImportController::class, 'historyShow'])->whereNumber('upload');
                Route::get('/imports/history/{upload}/errors', [AdminMusicImportController::class, 'historyErrors'])->whereNumber('upload');
                Route::post('/imports/template', [AdminMusicImportController::class, 'template']);
                Route::post('/imports/validate', [AdminMusicImportController::class, 'validateUpload']);
                Route::post('/imports/confirm', [AdminMusicImportController::class, 'confirm']);
            });
        });
    });

Route::prefix('internal/mail')
    ->middleware(['mail.gateway'])
    ->group(function (): void {
        Route::post('/send-otp', [InternalMailController::class, 'sendOtp'])->middleware('throttle:internal-mail-otp');
        Route::post('/send', [InternalMailController::class, 'send'])->middleware('throttle:internal-mail-send');
    });
Route::post('/chatbot/message', [ChatbotController::class, 'message']);
