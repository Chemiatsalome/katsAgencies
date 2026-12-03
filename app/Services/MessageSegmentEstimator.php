<?php

namespace App\Services;

/**
 * Communication corrections, section 14 — a display-only estimate of how
 * many SMS segments a message's ACTUAL final rendered text (real names,
 * amounts, links already substituted in) would take, for landlord-facing
 * previews ("this will use ~2 segments"). Deliberately NEVER used to
 * compute what's actually charged — this app's approved SMS charging
 * policy is a flat rate per message regardless of segment count (see
 * SmsWalletService::rate(), billed once per AppNotification row in
 * NotificationService::deliverSms()); inventing per-segment billing here
 * would contradict that already-approved policy, not correct it.
 */
class MessageSegmentEstimator
{
    private const GSM7_SINGLE = 160;

    private const GSM7_MULTIPART = 153;

    private const UNICODE_SINGLE = 70;

    private const UNICODE_MULTIPART = 67;

    /**
     * The GSM 03.38 "basic character set" plus the extension characters
     * AT (like most carriers) also bills as one septet each — close enough
     * for an estimate without needing the full extension-table lookup.
     */
    private const GSM7_PATTERN = '/^[@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#$%&\'()*+,\-.\/0-9:;<=>?A-Z¡ÄÖÑÜ§¿a-zäöñüà^{}\\\\\[~\]|€]*$/u';

    public function isGsm7(string $message): bool
    {
        return (bool) preg_match(self::GSM7_PATTERN, $message);
    }

    public function segments(string $message): int
    {
        $length = mb_strlen($message, 'UTF-8');

        if ($length === 0) {
            return 0;
        }

        $gsm7 = $this->isGsm7($message);
        $single = $gsm7 ? self::GSM7_SINGLE : self::UNICODE_SINGLE;

        if ($length <= $single) {
            return 1;
        }

        $multipart = $gsm7 ? self::GSM7_MULTIPART : self::UNICODE_MULTIPART;

        return (int) ceil($length / $multipart);
    }

    /** @return array{encoding: string, length: int, segments: int} */
    public function describe(string $message): array
    {
        return [
            'encoding' => $this->isGsm7($message) ? 'GSM-7' : 'Unicode',
            'length' => mb_strlen($message, 'UTF-8'),
            'segments' => $this->segments($message),
        ];
    }
}
