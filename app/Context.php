<?php

declare(strict_types=1);

namespace WebsiteManager;

use WebsiteManager\Audit\AuditLogger;
use WebsiteManager\Auth\AccountRepository;
use WebsiteManager\Auth\AuthService;
use WebsiteManager\Auth\PasswordHasher;
use WebsiteManager\Auth\Telegram\TelegramMfaService;
use WebsiteManager\Config\Configuration;
use WebsiteManager\Http\Request;
use WebsiteManager\Mail\MailService;
use WebsiteManager\Security\Csrf;
use WebsiteManager\Security\RateLimiter;
use WebsiteManager\Security\SessionManager;
use WebsiteManager\Support\ConfigChecker;
use WebsiteManager\Support\Logger;

/** Services construits une fois par requête. */
final readonly class Context
{
    public function __construct(
        public string $root,
        public Configuration $config,
        public Request $request,
        public Logger $logger,
        public AuditLogger $audit,
        public AccountRepository $accounts,
        public PasswordHasher $hasher,
        public SessionManager $session,
        public Csrf $csrf,
        public RateLimiter $limiter,
        public MailService $mailer,
        public TelegramMfaService $telegram,
        public AuthService $auth,
        public ConfigChecker $checker,
    ) {
    }
}
