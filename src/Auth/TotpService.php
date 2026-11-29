<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Auth;

use RobThree\Auth\TwoFactorAuth;
use RobThree\Auth\Providers\Qr\BaconQrCodeProvider;

/**
 * TOTP 2FA wrapper around robthree/twofactorauth + BaconQrCode.
 */
final class TotpService
{
    private TwoFactorAuth $tfa;

    public function __construct(string $issuer)
    {
        // SVG QR keeps the UI crisp without a PNG encoder extension
        $qr = new BaconQrCodeProvider(2, '#ffffff', '#15202b', 'svg');
        $this->tfa = new TwoFactorAuth($qr, $issuer);
    }

    public function createSecret(): string
    {
        return $this->tfa->createSecret();
    }

    public function verify(string $secret, string $code): bool
    {
        return $this->tfa->verifyCode($secret, trim($code));
    }

    public function getQrDataUri(string $email, string $secret): string
    {
        return $this->tfa->getQRCodeImageAsDataUri($email, $secret);
    }
}
