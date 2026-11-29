<?php

namespace App\Controllers;

use App\Models\SecurityLog;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\MailService;
use App\Services\PwaService;
use App\Services\TwoFactorService;
use App\Services\AuthIdentity;
use App\Services\AuthSettings;
use App\Services\EmailVerification;
use FBL\Auth;
use FBL\File;
use FBL\RateLimiter;
use FBL\Theme;

/**
 * Обрабатывает аутентификацию, регистрацию, восстановление пароля и профиль пользователя.
 */
class AuthController extends BaseController
{

    protected const MAX_LOGIN_ATTEMPTS = 5;
    protected const LOGIN_LOCK_SECONDS = 600;
    protected const TWO_FACTOR_PENDING_SECONDS = 300;
    protected const TWO_FACTOR_SETUP_SECONDS = 600;

    protected User $users;
    protected SiteSetting $settings;
    protected SecurityLog $securityLogs;

    /**
     * Инициализирует модель пользователей для всех сценариев авторизации.
     */
    public function __construct()
    {
        parent::__construct();
        $this->users = new User();
        $this->settings = new SiteSetting();
        $this->securityLogs = new SecurityLog();
    }

    /**
     * Показывает форму входа и обрабатывает попытку авторизации пользователя.
     */
    public function login()
    {
        if (request()->isGet()) {
            return Theme::render('auth/login', [
                'title' => return_translation('auth_login_title'),
                'auth_policy' => (new AuthSettings())->all(),
                'password_recovery_available' => $this->isSettingEnabled('allow_email_password_reset') && $this->mailService()->isEnabled(),
            ]);
        }

        $data = request()->getData();
        $data['login'] = trim((string)($data['identifier'] ?? $data['login'] ?? ''));
        $this->assertValidCsrfToken('/login', [
            'login' => $data['login'],
        ]);
        $errors = $this->users->validateLogin($data);

        if ($errors) {
            $this->setFormState([
                'login' => $data['login'],
            ], $errors);
            response()->redirect(base_href('/login'));
        }

        if ($this->isLoginLocked($data['login']) || !RateLimiter::attempt('auth.login.ip.' . client_ip(), 30, self::LOGIN_LOCK_SECONDS)) {
            $this->setFormState([
                'login' => $data['login'],
            ], [
                'login' => [return_translation('auth_login_rate_limited')],
            ]);
            session()->setFlash('error', return_translation('auth_login_rate_limited'));
            response()->redirect(base_href('/login'));
        }

        $matchedUserId = null;
        $user = Auth::validateCredentials([
            'login' => $data['login'],
            'password' => (string)($data['password'] ?? ''),
        ], true, $matchedUserId);
        if (!$user) {
            $this->securityLogs->record('login', 'failed', null, $matchedUserId, 'credentials_invalid');
            $this->setFormState([
                'login' => $data['login'],
            ], [
                'password' => [return_translation('auth_login_invalid_credentials')],
            ]);
            session()->setFlash('error', return_translation('auth_login_invalid_credentials'));
            response()->redirect(base_href('/login'));
        }

        if (Auth::requiresEmailVerification($user)) {
            $this->rememberEmailVerification((string)$user['email'], (int)$user['id']);
            $this->securityLogs->record('login', 'failed', null, (int)$user['id'], 'email_not_verified');
            $this->setFormState(['login' => $data['login']], [
                'login' => [return_translation('auth_email_not_verified')],
            ]);
            session()->setFlash('error', return_translation('auth_email_not_verified'));
            response()->redirect(base_href('/verify-email'));
        }

        if ($this->users->hasTwoFactorEnabled($user)) {
            session()->set('auth.two_factor_pending', [
                'user_id' => (int)$user['id'],
                'session_version' => (int)($user['session_version'] ?? 1),
                'login' => (string)$user['login'],
                'identifier' => $data['login'],
                'expires_at' => time() + self::TWO_FACTOR_PENDING_SECONDS,
            ]);
            $this->clearFormState();
            response()->redirect(base_href('/two-factor-challenge'));
        }

        Auth::loginUser($user);
        $this->securityLogs->record('login', 'success', (int)$user['id'], (int)$user['id']);
        $this->clearLoginThrottle($data['login']);
        $this->clearFormState();
        $this->flashTwoFactorResetNotice((int)$user['id']);
        session()->setFlash('success', return_translation('auth_login_success'));
        response()->redirect(apply_filters('auth_success_redirect', base_href('/profile')));
    }

    /**
     * Completes a sign-in protected by an authenticator code or recovery code.
     */
    public function twoFactorChallenge()
    {
        $pending = session()->get('auth.two_factor_pending');
        if (!is_array($pending) || (int)($pending['expires_at'] ?? 0) < time()) {
            session()->remove('auth.two_factor_pending');
            session()->setFlash('error', return_translation('auth_two_factor_challenge_expired'));
            response()->redirect(base_href('/login'));
        }

        $user = $this->users->findById((int)($pending['user_id'] ?? 0));
        if (!$user || !$this->users->hasTwoFactorEnabled($user)
            || (int)($pending['session_version'] ?? 0) !== (int)($user['session_version'] ?? 1)) {
            session()->remove('auth.two_factor_pending');
            response()->redirect(base_href('/login'));
        }

        if (request()->isGet()) {
            return Theme::render('auth/two_factor_challenge', [
                'title' => return_translation('auth_two_factor_challenge_title'),
            ]);
        }

        $this->assertValidCsrfToken('/two-factor-challenge');
        $code = trim((string)request()->post('code', ''));
        $throttleKey = 'auth.two-factor.' . (int)$user['id'] . '|' . client_ip();
        if (!RateLimiter::attempt($throttleKey, self::MAX_LOGIN_ATTEMPTS, self::LOGIN_LOCK_SECONDS)) {
            session()->setFlash('error', return_translation('auth_two_factor_rate_limited'));
            response()->redirect(base_href('/two-factor-challenge'));
        }

        $verified = $this->users->verifyTwoFactorCode($user, $code)
            || $this->users->consumeRecoveryCode((int)$user['id'], $code);
        if (!$verified) {
            $this->securityLogs->record('login_2fa', 'failed', (int)$user['id'], (int)$user['id'], '2fa_failed');
            $this->setFormState([], [
                'code' => [return_translation('auth_two_factor_invalid_code')],
            ]);
            session()->setFlash('error', return_translation('auth_two_factor_invalid_code'));
            response()->redirect(base_href('/two-factor-challenge'));
        }

        RateLimiter::clear($throttleKey);
        $this->clearLoginThrottle((string)($pending['identifier'] ?? $pending['login'] ?? $user['login'] ?? ''));
        session()->remove('auth.two_factor_pending');
        $this->clearFormState();
        Auth::loginUser($user);
        $this->securityLogs->record('login_2fa', 'success', (int)$user['id'], (int)$user['id']);
        $this->flashTwoFactorResetNotice((int)$user['id']);
        session()->setFlash('success', return_translation('auth_login_success'));
        response()->redirect(apply_filters('auth_success_redirect', base_href('/profile')));
    }

    public function twoFactorRecovery()
    {
        $pending = session()->get('auth.two_factor_pending');
        if (!is_array($pending) || (int)($pending['expires_at'] ?? 0) < time()) {
            session()->remove('auth.two_factor_pending');
            session()->setFlash('error', return_translation('auth_two_factor_challenge_expired'));
            response()->redirect(base_href('/login'));
        }

        $user = $this->users->findById((int)($pending['user_id'] ?? 0));
        if (!$user || !$this->users->hasTwoFactorEnabled($user)
            || (int)($pending['session_version'] ?? 0) !== (int)($user['session_version'] ?? 1)) {
            session()->remove('auth.two_factor_pending');
            response()->redirect(base_href('/login'));
        }

        if (request()->isGet()) {
            return Theme::render('auth/two_factor_recovery', [
                'title' => return_translation('auth_two_factor_recovery_title'),
                'two_factor_recovery_available' => $this->isSettingEnabled('allow_2fa_email_recovery') && (new MailService())->isEnabled(),
            ]);
        }

        $this->assertValidCsrfToken('/two-factor-recovery');

        $mailService = new MailService();
        if (!$this->isSettingEnabled('allow_2fa_email_recovery') || !$mailService->isEnabled()) {
            $this->securityLogs->record('two_factor_email_recovery_request', 'failed', (int)$user['id'], (int)$user['id'], 'mail_not_configured');
            session()->setFlash('error', return_translation('auth_mail_not_configured'));
            response()->redirect(base_href('/two-factor-recovery'));
        }

        if (!RateLimiter::attempt($this->twoFactorRecoveryThrottleKey((int)$user['id']), 3, 3600)) {
            session()->setFlash('success', return_translation('auth_two_factor_recovery_request_success'));
            response()->redirect(base_href('/two-factor-recovery'));
        }

        $token = $this->users->createTwoFactorRecoveryToken((int)$user['id']);
        if ($token === null) {
            session()->setFlash('error', return_translation('auth_two_factor_recovery_unavailable'));
            response()->redirect(base_href('/login'));
        }

        $mailSent = $mailService->sendTemplate(
            [(string)$user['email']],
            return_translation('auth_two_factor_recovery_email_subject'),
            'auth/two_factor_recovery_email',
            [
                'reset_url' => base_href('/two-factor-recovery/reset?token=' . urlencode($token)),
                'expires_in_minutes' => 60,
            ]
        );

        if (!$mailSent) {
            $this->securityLogs->record('two_factor_email_recovery_request', 'failed', (int)$user['id'], (int)$user['id'], 'mail_failed');
            session()->setFlash('error', return_translation('auth_two_factor_recovery_request_error'));
            response()->redirect(base_href('/two-factor-recovery'));
        }

        $this->securityLogs->record('two_factor_email_recovery_request', 'success', (int)$user['id'], (int)$user['id']);
        session()->setFlash('success', return_translation('auth_two_factor_recovery_request_success'));
        response()->redirect(base_href('/two-factor-recovery'));
    }

    public function resetTwoFactorRecovery()
    {
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store');
        $token = trim((string)(request()->isGet() ? request()->get('token', '') : request()->post('token', '')));
        $recovery = $token !== '' ? $this->users->findActiveTwoFactorRecoveryByToken($token) : false;
        if (!$recovery) {
            session()->setFlash('error', return_translation('auth_two_factor_recovery_invalid_token'));
            response()->redirect(base_href('/login'));
        }

        if (request()->isGet()) {
            return Theme::render('auth/two_factor_recovery_confirm', [
                'title' => return_translation('auth_two_factor_recovery_title'),
                'token' => $token,
                'seo_robots' => 'noindex,nofollow',
            ]);
        }
        $this->assertValidCsrfToken('/two-factor-recovery/reset?token=' . urlencode($token));
        $resetUser = $this->users->resetTwoFactorByRecoveryToken($token);
        if (!$resetUser) {
            session()->setFlash('error', return_translation('auth_two_factor_recovery_invalid_token'));
            response()->redirect(base_href('/login'));
        }

        session()->remove('auth.two_factor_pending');
        $this->securityLogs->record('two_factor_email_recovery_complete', 'success', (int)$resetUser['user_id'], (int)$resetUser['user_id']);
        $this->sendSecurityNotification(
            [(string)$resetUser['email']],
            return_translation('auth_two_factor_recovery_notice_subject'),
            'auth/two_factor_recovery_notice_email',
            []
        );
        session()->setFlash('success', return_translation('auth_two_factor_recovery_complete'));
        response()->redirect(base_href('/login'));
    }

    /**
     * Принимает запрос на восстановление пароля и отправляет письмо со ссылкой сброса.
     */
    public function forgotPassword()
    {
        $data = [
            'reset_email' => mb_strtolower(trim((string)request()->post('reset_email', ''))),
        ];

        $this->assertValidCsrfToken('/login', $data);
        $errors = $this->users->validatePasswordResetRequest([
            'email' => $data['reset_email'],
        ]);

        if ($errors) {
            $this->setFormState($data, $errors);
            response()->redirect(base_href('/login'));
        }

        $emailThrottle = 'auth.password-reset.email.' . hash('sha256', $data['reset_email']);
        if (!RateLimiter::attempt('auth.password-reset.burst.' . client_ip(), 10, 60)
            || !RateLimiter::attempt($this->passwordResetThrottleKey(), 3, 3600)
            || !RateLimiter::attempt($emailThrottle, 1, 60)) {
            $this->setFormState($data, []);
            session()->setFlash('error', return_translation('auth_reset_request_limited'));
            response()->redirect(base_href('/login'));
        }

        if (!$this->users->findByEmail($data['reset_email'])) {
            $message = return_translation('auth_reset_email_not_found');
            $this->setFormState($data, ['reset_email' => [$message]]);
            session()->setFlash('error', $message);
            response()->redirect(base_href('/login'));
        }

        $mailService = $this->mailService();
        if (!$this->isSettingEnabled('allow_email_password_reset') || !$mailService->isEnabled()) {
            $this->securityLogs->record('password_reset_request', 'failed', null, null, 'mail_not_configured');
            $this->clearFormState();
            session()->setFlash('error', return_translation('auth_mail_not_configured'));
            response()->redirect(base_href('/login'));
        }

        $token = $this->users->createPasswordResetToken($data['reset_email']);
        if ($token !== null) {
            try {
                $mailSent = $mailService->sendTemplate(
                    [$data['reset_email']],
                    return_translation('auth_reset_email_subject'),
                    'auth/password_reset_email',
                    [
                        'reset_url' => base_href('/reset-password?token=' . urlencode($token)),
                        'expires_in_minutes' => 60,
                    ]
                );
            } catch (\Throwable) { $mailSent = false; }

            if (!$mailSent) {
                $this->users->discardPasswordResetToken($token);
                RateLimiter::clear($this->passwordResetThrottleKey());
                RateLimiter::clear($emailThrottle);
                $this->securityLogs->record('password_reset_request', 'failed', null, null, 'mail_failed');
                $this->setFormState($data, []);
                session()->setFlash('error', return_translation('auth_reset_request_error'));
                response()->redirect(base_href('/login'));
            }
        } else {
            // The account may have changed between lookup and token creation.
            $message = return_translation('auth_reset_email_not_found');
            $this->setFormState($data, ['reset_email' => [$message]]);
            session()->setFlash('error', $message);
            response()->redirect(base_href('/login'));
        }

        $this->securityLogs->record('password_reset_request', 'success', null, null);
        $this->clearFormState();
        session()->setFlash('success', return_translation('auth_reset_request_success'));
        response()->redirect(base_href('/login'));
    }

    /**
     * Показывает форму сброса пароля и обрабатывает установку нового пароля по токену.
     */
    public function resetPassword()
    {
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store');
        // POST is authoritative. A stale/empty query parameter must not replace
        // the token carried by the password form.
        $token = trim((string)(request()->isGet() ? request()->get('token', '') : request()->post('token', '')));
        $resetRequest = $token !== '' ? $this->users->findActivePasswordResetByToken($token) : false;

        if (request()->isGet()) {
            if (!$resetRequest) {
                session()->setFlash('error', return_translation('auth_reset_invalid_token'));
                response()->redirect(base_href('/login'));
            }

            return Theme::render('auth/reset_password', [
                'title' => return_translation('auth_reset_title'),
                'token' => $token,
                'reset_request' => $resetRequest,
            ]);
        }

        $this->assertValidCsrfToken('/reset-password?token=' . urlencode($token), [
            'token' => $token,
        ]);

        if (!$resetRequest) {
            $this->securityLogs->record('password_reset_complete', 'failed', null, null, $this->users->passwordResetTokenFailureReason($token));
            session()->setFlash('error', return_translation('auth_reset_invalid_token'));
            response()->redirect(base_href('/login'));
        }

        $data = [
            'token' => $token,
            'password' => (string)request()->post('password', ''),
            'password_confirmation' => (string)request()->post('password_confirmation', ''),
        ];

        $errors = $this->users->validatePasswordReset($data);
        if ($errors) {
            $this->setFormState([
                'token' => $token,
            ], $errors);
            response()->redirect(base_href('/reset-password?token=' . urlencode($token)));
        }

        if (!$this->users->resetPasswordByToken($token, $data['password'])) {
            $reason = $this->users->passwordResetFailureReason();
            $this->securityLogs->record('password_reset_complete', 'failed', null, (int)$resetRequest['user_id'], $reason, $this->users->passwordResetFailureDetails());
            session()->setFlash('error', return_translation(in_array($reason, ['storage_failure', 'token_claim_failed'], true) ? 'auth_reset_save_error' : 'auth_reset_invalid_token'));
            response()->redirect(base_href('/login'));
        }

        $this->securityLogs->record('password_reset_complete', 'success', null, (int)$resetRequest['user_id']);
        $this->clearFormState();
        session()->setFlash('success', return_translation('auth_reset_success'));
        response()->redirect(base_href('/login'));
    }

    /**
     * Показывает форму регистрации и создаёт нового пользователя.
     */
    public function register()
    {
        if (request()->isGet()) {
            return Theme::render('auth/register', [
                'title' => return_translation('auth_register_title'),
                'auth_policy' => (new AuthSettings())->all(),
            ]);
        }

        $data = request()->getData();
        $data['login'] = trim((string)($data['login'] ?? ''));
        $data['email'] = mb_strtolower(trim((string)($data['email'] ?? '')));
        $data['phone'] = trim((string)($data['phone'] ?? ''));
        $data['privacy_accepted'] = !empty($data['privacy_accepted']) ? 1 : 0;
        $this->assertValidCsrfToken('/register', [
            'name' => trim((string)($data['name'] ?? '')),
            'login' => $data['login'],
            'email' => $data['email'],
            'phone' => $data['phone'],
        ]);
        $errors = $this->users->validateRegistration($data);
        if (empty($data['privacy_accepted'])) {
            $errors['privacy_accepted'][] = return_translation('auth_validation_privacy_required');
        }

        if ($errors) {
            $this->setFormState([
                'name' => trim((string)($data['name'] ?? '')),
                'login' => $data['login'],
                'email' => $data['email'],
                'phone' => $data['phone'],
                'privacy_accepted' => $data['privacy_accepted'],
            ], $errors);
            response()->redirect(base_href('/register'));
        }

        $verificationRequired = (new AuthSettings())->emailVerificationRequired();
        if (!AuthIdentity::available() || ($verificationRequired && !EmailVerification::codesAvailable())) {
            session()->setFlash('error', return_translation('auth_schema_required'));
            response()->redirect(base_href('/register'));
        }
        if ($verificationRequired && !$this->mailService()->isEnabled()) {
            session()->setFlash('error', return_translation(AuthIdentity::available() ? 'auth_mail_not_configured' : 'auth_schema_required'));
            response()->redirect(base_href('/register'));
        }
        if (!RateLimiter::attempt('auth.registration.' . client_ip(), 5, 3600)) {
            session()->setFlash('error', return_translation('auth_login_rate_limited'));
            response()->redirect(base_href('/register'));
        }
        try {
            $userId = $this->users->create($data);
        } catch (\PDOException) {
            $this->securityLogs->record('registration', 'failed', null, null, 'identifier_conflict_or_storage_failure');
            session()->setFlash('error', return_translation('auth_registration_conflict'));
            response()->redirect(base_href('/register'));
        }
        $this->clearFormState();
        $this->securityLogs->record('registration', 'success', $userId, $userId);
        $registered = $this->users->findById($userId);
        // Use the policy saved with the account, not a setting read before creation.
        if (!Auth::requiresEmailVerification($registered)) {
            session()->remove('auth.email_verification');
            Auth::loginUser($registered);
            session()->setFlash('success', return_translation('auth_login_success'));
            response()->redirect(base_href('/profile'));
        }
        $this->rememberEmailVerification($data['email'], $userId, true);
        $sent = (new EmailVerification($this->mailService()))->request($userId);
        session()->setFlash($sent ? 'success' : 'warning', return_translation($sent ? 'auth_verify_registration_notice' : 'auth_verify_send_failed'));
        response()->redirect(base_href('/verify-email'));
    }

    public function verifyEmail()
    {
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store');
        $service = new EmailVerification($this->mailService());
        $context = $this->emailVerificationContext();
        $signedIn = get_user();
        $account = $signedIn ? $this->users->findById((int)$signedIn['id']) : false;
        $email = $account ? AuthIdentity::email((string)($account['pending_email'] ?: $account['email'])) : (string)($context['email'] ?? '');
        $token = trim((string)(request()->isGet() ? request()->get('token', '') : request()->post('token', '')));
        if (request()->isGet()) return Theme::render('auth/verify_email', [
            'title' => return_translation('auth_verify_title'), 'token' => $service->valid($token) ? $token : '',
            'verification_email' => $email,
            'verification_code_ready' => EmailVerification::codesAvailable(),
            'verification_required' => (new AuthSettings())->emailVerificationRequired(),
            'seo_robots' => 'noindex,nofollow',
        ]);
        $this->assertValidCsrfToken('/verify-email');
        if (!$account) $email = AuthIdentity::email((string)request()->post('email', ''));
        if (AuthIdentity::validEmail($email)) {
            if (($context['email'] ?? '') !== $email) $this->rememberEmailVerification($email);
            $context = $this->emailVerificationContext();
        }
        if (request()->post('verification_action') === 'resend') {
            if (RateLimiter::attempt('auth.verify.resend.' . client_ip(), 20, 3600)) {
                if ($account) $service->request((int)$account['id']);
                else $service->resendForAddress($email);
            }
            session()->setFlash('success', return_translation('auth_verify_resend_notice'));
            response()->redirect(base_href('/verify-email'));
        }
        if (request()->post('verification_action') === 'confirm_code') {
            $expectedId = $account ? (int)$account['id'] : (int)($context['user_id'] ?? 0);
            $confirmed = $service->confirmCode($email, trim((string)request()->post('verification_code', '')), $expectedId ?: null);
            if (!$confirmed) {
                $this->setFormState([], ['verification_code' => [return_translation('auth_verify_code_invalid')]]);
                session()->setFlash('error', return_translation('auth_verify_code_invalid'));
                response()->redirect(base_href('/verify-email'));
            }
            $this->clearFormState();
            session()->remove('auth.email_verification');
            if ($account) {
                if (AuthIdentity::email((string)$account['email']) !== $email) {
                    Auth::logout();
                } else {
                    Auth::setUser();
                    session()->setFlash('success', return_translation('auth_verify_success'));
                    response()->redirect(base_href('/profile/settings?section=information'));
                }
            } elseif (!empty($context['registration']) && $expectedId > 0) {
                $registered = $this->users->findById($expectedId);
                if ($registered && !empty($registered['email_verified_at']) && !Auth::requiresEmailVerification($registered)
                    && AuthIdentity::email((string)$registered['email']) === $email && !$this->users->hasTwoFactorEnabled($registered)) {
                    Auth::loginUser($registered);
                    session()->setFlash('success', return_translation('auth_verify_success'));
                    response()->redirect(base_href('/profile'));
                }
            }
            session()->setFlash('success', return_translation('auth_verify_success'));
            response()->redirect(base_href('/login'));
        }
        $confirmed = $service->confirm($token);
        session()->setFlash($confirmed ? 'success' : 'error', return_translation($confirmed ? 'auth_verify_success' : 'auth_verify_invalid'));
        response()->redirect(base_href('/login'));
    }

    protected function rememberEmailVerification(string $email, int $userId = 0, bool $registration = false): void
    {
        session()->set('auth.email_verification', [
            'email' => AuthIdentity::email($email), 'user_id' => $userId,
            'registration' => $registration, 'created_at' => time(),
        ]);
    }

    protected function emailVerificationContext(): array
    {
        $context = session()->get('auth.email_verification');
        if (!is_array($context) || (int)($context['created_at'] ?? 0) < time() - 86400
            || !AuthIdentity::validEmail((string)($context['email'] ?? ''))) return [];
        return $context;
    }

    protected function mailService(): MailService
    {
        return new MailService();
    }

    /**
     * Открывает настройки аккаунта.
     */
    public function settings()
    {
        return $this->profile(true);
    }

    /**
     * Показывает обзор или настройки; принимает также старые формы профиля.
     */
    public function sessions() { return $this->profile(true, 'sessions'); }
    public function favorites() { return $this->profile(true, 'favorites'); }

    public function profile(bool $isSettings = false, ?string $forcedSection = null)
    {
        $user = $this->users->findById((int)get_user()['id']);

        if (!$user) {
            logout();
            session()->setFlash('error', return_translation('auth_profile_not_found'));
            response()->redirect(base_href('/login'));
        }

        $settingsSection = $forcedSection ?? (string)request()->get('section', 'information');
        if (!in_array($settingsSection, ['information', 'security', 'notifications', 'sessions', 'favorites'], true)) {
            $settingsSection = 'information';
        }

        $twoFactorSetup = session()->get('auth.two_factor_setup');
        if (
            is_array($twoFactorSetup)
            && (
                (int)($twoFactorSetup['user_id'] ?? 0) !== (int)$user['id']
                || (int)($twoFactorSetup['expires_at'] ?? 0) < time()
            )
        ) {
            session()->remove('auth.two_factor_setup');
            $twoFactorSetup = null;
        }

        if (request()->isPost()) {
            $action = trim((string)request()->post('profile_action', 'avatar'));

            $targetSection = $action === 'password' || str_starts_with($action, 'two_factor_')
                ? 'security' : 'information';
            $settingsUrl = '/profile/settings?section=' . $targetSection;
            $this->assertValidCsrfToken($settingsUrl);

            if ($action === 'two_factor_prepare') {
                $currentPassword = (string)request()->post('current_password', '');
                if (!password_verify($currentPassword, (string)$user['password'])) {
                    $this->setFormState([], [
                        'two_factor_current_password' => [return_translation('auth_validation_current_password')],
                    ]);
                    response()->redirect(base_href($settingsUrl));
                }

                $twoFactor = new TwoFactorService();
                $secret = $twoFactor->generateSecret();
                session()->set('auth.two_factor_setup', [
                    'user_id' => (int)$user['id'],
                    'secret' => $secret,
                    'expires_at' => time() + self::TWO_FACTOR_SETUP_SECONDS,
                ]);
                $this->clearFormState();
                response()->redirect(base_href($settingsUrl));
            }

            if ($action === 'two_factor_confirm') {
                $setup = session()->get('auth.two_factor_setup');
                $code = trim((string)request()->post('code', ''));
                if (
                    !is_array($setup)
                    || (int)($setup['user_id'] ?? 0) !== (int)$user['id']
                    || (int)($setup['expires_at'] ?? 0) < time()
                ) {
                    session()->remove('auth.two_factor_setup');
                    session()->setFlash('error', return_translation('auth_two_factor_setup_expired'));
                    response()->redirect(base_href($settingsUrl));
                }

                $twoFactor = new TwoFactorService();
                if (!$twoFactor->verifyCode((string)$setup['secret'], $code)) {
                    $this->setFormState([], [
                        'two_factor_code' => [return_translation('auth_two_factor_invalid_code')],
                    ]);
                    response()->redirect(base_href($settingsUrl));
                }

                $recoveryCodes = $twoFactor->generateRecoveryCodes();
                $this->users->enableTwoFactor((int)$user['id'], (string)$setup['secret'], $recoveryCodes);
                session()->remove('auth.two_factor_setup');
                session()->set('auth.two_factor_recovery_codes', $recoveryCodes);
                $this->securityLogs->record('two_factor_enabled', 'success', (int)$user['id'], (int)$user['id']);
                $this->securityLogs->record('two_factor_recovery_codes_created', 'success', (int)$user['id'], (int)$user['id']);
                $this->clearFormState();
                session()->setFlash('success', return_translation('auth_two_factor_enabled'));
                response()->redirect(base_href($settingsUrl));
            }

            if ($action === 'two_factor_disable') {
                $currentPassword = (string)request()->post('current_password', '');
                $code = trim((string)request()->post('code', ''));
                $validPassword = password_verify($currentPassword, (string)$user['password']);
                $validCode = $validPassword && (
                    $this->users->verifyTwoFactorCode($user, $code)
                    || $this->users->consumeRecoveryCode((int)$user['id'], $code)
                );

                if (!$validPassword || !$validCode) {
                    $this->setFormState([], [
                        'two_factor_disable' => [return_translation('auth_two_factor_disable_invalid')],
                    ]);
                    response()->redirect(base_href($settingsUrl));
                }

                $this->users->disableTwoFactor((int)$user['id']);
                $this->securityLogs->record('two_factor_disabled', 'success', (int)$user['id'], (int)$user['id']);
                session()->remove('auth.two_factor_setup');
                $this->clearFormState();
                session()->setFlash('success', return_translation('auth_two_factor_disabled'));
                response()->redirect(base_href($settingsUrl));
            }

            if ($action === 'details' || $action === 'password') {
                $data = [
                    'name' => trim((string)request()->post('name', '')),
                    'login' => trim((string)request()->post('login', '')),
                    'email' => mb_strtolower(trim((string)request()->post('email', ''))),
                    'phone' => trim((string)request()->post('phone', $user['phone_normalized'] ?? '')),
                    'current_password' => (string)request()->post('current_password', ''),
                    'password' => (string)request()->post('password', ''),
                    'password_confirmation' => (string)request()->post('password_confirmation', ''),
                ];

                if ($action === 'password') {
                    // Password changes cannot overwrite account information.
                    $data['name'] = (string)$user['name'];
                    $data['login'] = (string)$user['login'];
                    $data['email'] = (string)$user['email'];
                    $data['phone'] = (string)($user['phone_normalized'] ?? '');
                } elseif ($isSettings) {
                    $data['password'] = '';
                    $data['password_confirmation'] = '';
                }

                $errors = $this->users->validateProfileUpdate($data, (int)$user['id']);
                if ($action === 'password' && $data['password'] === '') {
                    $errors['password'][] = return_translation('auth_settings_password_required');
                }
                if (!empty($errors)) {
                    $this->setFormState([
                        'name' => $data['name'],
                        'login' => $data['login'],
                        'email' => $data['email'],
                        'phone' => $data['phone'],
                    ], $errors);
                    response()->redirect(base_href($settingsUrl));
                }

                $emailChanged = $data['email'] !== AuthIdentity::email((string)$user['email']);
                $targetEmail = $data['email'];
                if ($emailChanged && AuthIdentity::available()) {
                    $data['email'] = (string)$user['email'];
                }
                try {
                    $this->users->updateProfile((int)$user['id'], $data);
                } catch (\PDOException) {
                    $this->securityLogs->record('profile_identity_update', 'failed', (int)$user['id'], (int)$user['id'], 'identifier_conflict_or_storage_failure');
                    session()->setFlash('error', return_translation('auth_registration_conflict'));
                    response()->redirect(base_href($settingsUrl));
                }
                if ($emailChanged && AuthIdentity::available()) {
                    $sent = (new EmailVerification($this->mailService()))->request((int)$user['id'], $targetEmail);
                    if ($sent) $this->rememberEmailVerification($targetEmail, (int)$user['id']);
                    session()->setFlash('warning', return_translation($sent ? 'auth_verify_change_notice' : 'auth_verify_change_retry'));
                }
                if ($data['password'] !== '') {
                    // Keep this freshly password-confirmed device signed in;
                    // the incremented version invalidates all older sessions.
                    Auth::loginUser($this->users->findById((int)$user['id']));
                } else {
                    Auth::setUser();
                    Auth::rotateSession();
                }
                $this->clearFormState();
                session()->setFlash('success', return_translation('auth_profile_updated'));
                response()->redirect(base_href($settingsUrl));
            }

            if ($action !== 'avatar') {
                response()->redirect(base_href($settingsUrl));
            }

            $avatarFile = new File('avatar_file');

            if (!$avatarFile->isFile && $avatarFile->getError() === UPLOAD_ERR_NO_FILE) {
                session()->set('form_errors', [
                    'avatar_file' => [return_translation('auth_profile_avatar_required')],
                ]);
                session()->setFlash('error', return_translation('auth_profile_avatar_required'));
                response()->redirect(base_href($settingsUrl));
            }

            $errors = $this->users->validateAvatarFile($avatarFile);
            if (!empty($errors)) {
                session()->set('form_errors', $errors);
                session()->setFlash('error', $errors['avatar_file'][0] ?? return_translation('auth_profile_avatar_upload_error'));
                response()->redirect(base_href($settingsUrl));
            }

            $avatar = $this->users->storeAvatar($avatarFile, $user['avatar'] ?? null);
            if ($avatar === false) {
                session()->set('form_errors', [
                    'avatar_file' => [return_translation('auth_profile_avatar_upload_error')],
                ]);
                session()->setFlash('error', return_translation('auth_profile_avatar_upload_error'));
                response()->redirect(base_href($settingsUrl));
            }

            $this->users->updateAvatar((int)$user['id'], $avatar);
            Auth::setUser();
            $this->clearFormState();
            session()->setFlash('success', return_translation('auth_profile_avatar_updated'));
            response()->redirect(base_href($settingsUrl));
        }

        $recoveryCodes = [];
        if ($isSettings && $settingsSection === 'security') {
            $recoveryCodes = session()->get('auth.two_factor_recovery_codes', []);
            session()->remove('auth.two_factor_recovery_codes');
        }
        $twoFactor = new TwoFactorService();
        $twoFactorUri = $isSettings && $settingsSection === 'security' && is_array($twoFactorSetup)
            ? $twoFactor->provisioningUri(
                (string)$twoFactorSetup['secret'],
                (string)($user['email'] ?? $user['login']),
                (string)site_setting('site_title', SITE_NAME)
            )
            : '';

        $favorites = $isSettings && $settingsSection === 'favorites' && \App\Models\UserFavorite::available()
            ? (new \App\Models\UserFavorite())->paginatedPosts((int)$user['id']) : null;
        if (is_array($favorites)) {
            $items = apply_filters('public_posts_before_render', $favorites['items'], get_user() ?: []);
            $favorites['items'] = is_array($items) ? $items : [];
        }

        return Theme::render($isSettings ? 'auth/settings' : 'auth/profile', [
            'title' => return_translation($isSettings && $settingsSection === 'favorites' ? 'account_favorites' : ($isSettings && $settingsSection === 'sessions' ? 'account_sessions' : ($isSettings ? 'auth_settings_title' : 'auth_profile_title'))),
            'is_settings' => $isSettings,
            'settings_section' => $settingsSection,
            'user' => $user,
            'user_favorites' => $favorites,
            'user_sessions' => $isSettings && $settingsSection === 'sessions' && \App\Services\UserSessionService::available()
                ? (new \App\Services\UserSessionService())->paginated((int)$user['id'], session_id()) : null,
            'two_factor_setup' => $twoFactorSetup,
            'two_factor_uri' => $twoFactorUri,
            'two_factor_qr_code' => $twoFactor->qrCodeDataUri($twoFactorUri),
            'two_factor_recovery_codes' => is_array($recoveryCodes) ? $recoveryCodes : [],
            'push_status' => (new PwaService())->pushStatusForUser((int)$user['id']),
        ]);
    }

    /**
     * Завершает пользовательскую сессию и перенаправляет на главную страницу.
     */
    public function logout()
    {
        // An old tab may submit logout after another tab already signed out.
        // There is no authenticated state left to change in that case.
        if (!check_auth()) response()->redirect(base_href('/'));

        // This route delegates CSRF validation here so an expired form can
        // return to a fresh profile instead of showing a bare 419 page.
        // Never sign out an authenticated session with an invalid token.
        if (!app()->router->checkCSRFToken()) {
            $userId = (int)(get_user()['id'] ?? 0);
            $this->securityLogs->record('logout', 'denied', $userId, $userId, 'csrf_invalid');
            session()->setFlash('warning', return_translation('auth_logout_retry'));
            response()->redirect(base_href('/profile'));
        }
        $userId = (int)(get_user()['id'] ?? 0);
        logout();
        $this->securityLogs->record('logout', 'success', $userId, $userId);
        session()->setFlash('success', return_translation('auth_profile_logout_success'));
        response()->redirect(base_href('/'));
    }

    /**
     * Сохраняет данные формы и ошибки в сессию для повторного отображения.
     */
    protected function setFormState(array $data, array $errors): void
    {
        session()->set('form_data', $data);
        session()->set('form_errors', $errors);
    }

    /**
     * Очищает временные данные формы и ошибки из сессии.
     */
    protected function clearFormState(): void
    {
        session()->remove('form_data');
        session()->remove('form_errors');
    }

    /**
     * Проверяет, заблокированы ли попытки входа для указанного логина.
     */
    protected function isLoginLocked(string $login): bool
    {
        return !RateLimiter::attempt(
            $this->loginThrottleKey($login),
            self::MAX_LOGIN_ATTEMPTS,
            self::LOGIN_LOCK_SECONDS
        );
    }

    /**
     * Сбрасывает состояние ограничения попыток входа для логина.
     */
    protected function clearLoginThrottle(string $login): void
    {
        RateLimiter::clear($this->loginThrottleKey($login));
    }

    /**
     * Формирует ключ сессии для хранения ограничений входа по логину и IP-адресу.
     */
    protected function loginThrottleKey(string $login): string
    {
        $ip = client_ip();
        try { $phone = AuthIdentity::phone($login); } catch (\InvalidArgumentException) { $phone = null; }
        $identifier = $phone ?? AuthIdentity::email($login);
        return 'auth.login.' . hash('sha256', $identifier) . '|' . $ip;
    }

    protected function passwordResetThrottleKey(): string
    {
        $ip = client_ip();

        return 'auth.password-reset|' . $ip;
    }

    protected function twoFactorRecoveryThrottleKey(int $userId): string
    {
        return 'auth.two-factor-recovery.' . $userId . '|' . client_ip();
    }

    protected function isSettingEnabled(string $key): bool
    {
        return $this->settings->get($key, '1') === '1';
    }

    protected function sendSecurityNotification(array $recipients, string $subject, string $template, array $data): void
    {
        try {
            $mailService = new MailService();
            if ($mailService->isEnabled()) {
                $mailService->sendTemplate($recipients, $subject, $template, $data);
            }
        } catch (\Throwable) {
        }
    }

    protected function flashTwoFactorResetNotice(int $userId): void
    {
        $user = $this->users->findById($userId);
        if (!$user || empty($user['two_factor_reset_notice'])) {
            return;
        }

        $this->users->clearTwoFactorResetNotice($userId);
        session()->setFlash('warning', return_translation('auth_two_factor_admin_reset_notice'));
    }

    /**
     * Проверяет сессионный CSRF-токен и возвращает пользователя на форму при ошибке.
     */
    protected function assertValidCsrfToken(string $redirectPath, array $formData = []): void
    {
        $sessionToken = (string)session()->get('needCSRFToken', '');
        $requestToken = (string)request()->post('needCSRFToken', '');

        if ($sessionToken !== '' && $requestToken !== '' && hash_equals($sessionToken, $requestToken)) {
            // It is a session token, not a single-use form nonce. Rotating on
            // every submit invalidates other tabs and persistent navigation.
            // Authentication/session changes still rotate it in FBL\Auth.
            return;
        }

        if ($sessionToken === '') app()->regenerateCSRFToken();

        if ($formData !== []) {
            session()->set('form_data', $formData);
        }

        session()->set('form_errors', [
            'needCSRFToken' => [return_translation('tpl_security_error')],
        ]);
        session()->setFlash('error', return_translation('tpl_security_error'));
        response()->redirect(base_href($redirectPath));
    }

}
