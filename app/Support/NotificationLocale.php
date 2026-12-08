<?php

namespace App\Support;

/** Translate only recognized system messages, never arbitrary customer content. */
final class NotificationLocale
{
    public static function copy(string $title, string $body, string $locale): array
    {
        $locale = AppLocale::normalize($locale);
        $titles = [
            'Quotation signed!' => ['fr'=>'Devis signé !','de'=>'Angebot unterschrieben!','it'=>'Preventivo firmato!'],
            'Document signed' => ['fr'=>'Document signé','de'=>'Dokument unterschrieben','it'=>'Documento firmato'],
            'Reminder due' => ['fr'=>'Rappel arrivé à échéance','de'=>'Erinnerung fällig','it'=>'Promemoria in scadenza'],
        ];
        $translatedTitle = $titles[$title][$locale] ?? $title;
        if (preg_match('/^Reminder due: (.+)$/us', $title, $m)) {
            $translatedTitle = ($titles['Reminder due'][$locale] ?? 'Reminder due').': '.$m[1];
        }
        if (preg_match('/^(.+) has signed your quotation (.+)\. Tap to view the signed document\.$/us', $body, $m)) {
            $body = match ($locale) {
                'fr' => $m[1].' a signé votre devis '.$m[2].'. Appuyez pour consulter le document signé.',
                'de' => $m[1].' hat Ihr Angebot '.$m[2].' unterschrieben. Tippen Sie, um das signierte Dokument anzusehen.',
                'it' => $m[1].' ha firmato il tuo preventivo '.$m[2].'. Tocca per visualizzare il documento firmato.',
                default => $body,
            };
        } elseif ($body === 'A signed document is ready for review.') {
            $body = match ($locale) {
                'fr'=>'Un document signé est prêt à être consulté.',
                'de'=>'Ein unterschriebenes Dokument steht zur Prüfung bereit.',
                'it'=>'Un documento firmato è pronto per la consultazione.',
                default=>$body,
            };
        } elseif (preg_match('/^Your reminder is due on (.+)\.$/us', $body, $m)) {
            $body = match ($locale) {
                'fr'=>'Votre rappel arrive à échéance le '.$m[1].'.',
                'de'=>'Ihre Erinnerung ist am '.$m[1].' fällig.',
                'it'=>'Il tuo promemoria scade il '.$m[1].'.',
                default=>$body,
            };
        }
        return [$translatedTitle, $body];
    }
}
