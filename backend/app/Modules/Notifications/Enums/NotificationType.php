<?php

namespace App\Modules\Notifications\Enums;

/**
 * Événements notifiés au joueur (contrat V2-E04). La messagerie du site les reçoit tous ; l'e-mail est activé par
 * défaut ; le SMS n'existe que pour les événements importants (D-15, SE-8) et reste désactivé par défaut.
 */
enum NotificationType: string
{
    case TicketWon = 'ticket_won';
    case TicketCorrected = 'ticket_corrected';
    case DepositCredited = 'deposit_credited';
    case WithdrawalPaid = 'withdrawal_paid';
    case WithdrawalFailed = 'withdrawal_failed';
    case KycApproved = 'kyc_approved';
    case KycRejected = 'kyc_rejected';
    case ComplaintReplied = 'complaint_replied';
    // Retrait cash (V2-H13) : une pièce d'identité du joueur a servi pour la première fois à un retrait au guichet.
    case IdDocumentUsed = 'id_document_used';
    // Retrait cash (V2-H13, lot 3) : numéro d'une pièce changé par le support (Super Admin).
    case IdDocumentChanged = 'id_document_changed';

    /** SMS proposé au joueur (D-15, SE-8) : retrait versé et KYC refusé seulement. */
    public function smsAllowed(): bool
    {
        return in_array($this, [self::WithdrawalPaid, self::KycRejected], true);
    }

    public function defaultEmail(): bool
    {
        return true;
    }

    public function defaultSms(): bool
    {
        return false;
    }
}
