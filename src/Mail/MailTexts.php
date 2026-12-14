<?php

declare(strict_types=1);

namespace Croon\Mail;

/**
 * The words of the emails Croon sends, in the panel's languages. They are
 * few, so they live here rather than in a translation framework the server
 * does not otherwise need. Each email is plain text.
 */
final class MailTexts
{
    /** The languages emails are written in; the first is the fallback. */
    public const array LOCALES = ['en', 'ca', 'es', 'fr', 'it', 'de', 'pt'];

    /** The languages whose greeting sets the name off with a comma: "Hola, Ada:". */
    private const array COMMA_BEFORE_NAME = ['ca', 'es', 'pt'];

    private const array PASSWORD_RESET = [
        'en' => [
            'subject' => 'Reset your password for {project}',
            'text' => "Hello{name},\n\n"
                . "Someone asked to reset the password of your account ({email}) in {project}. To choose a new password, open this link:\n\n"
                . "{link}\n\n"
                . "The link works once, for 24 hours. If you did not ask for it, you can ignore this email: your password stays as it is.\n",
        ],
        'ca' => [
            'subject' => 'Restableix la contrasenya de {project}',
            'text' => "Hola{name}:\n\n"
                . "Algú ha demanat restablir la contrasenya del teu compte ({email}) a {project}. Per triar-ne una de nova, obre aquest enllaç:\n\n"
                . "{link}\n\n"
                . "L'enllaç funciona una sola vegada durant 24 hores. Si no ho has demanat tu, pots ignorar aquest correu: la contrasenya no canviarà.\n",
        ],
        'es' => [
            'subject' => 'Restablece la contraseña de {project}',
            'text' => "Hola{name}:\n\n"
                . "Alguien ha pedido restablecer la contraseña de tu cuenta ({email}) en {project}. Para elegir una nueva, abre este enlace:\n\n"
                . "{link}\n\n"
                . "El enlace funciona una sola vez durante 24 horas. Si no lo has pedido tú, puedes ignorar este correo: tu contraseña seguirá igual.\n",
        ],
        'fr' => [
            'subject' => 'Réinitialisez votre mot de passe pour {project}',
            'text' => "Bonjour{name},\n\n"
                . "Quelqu’un a demandé à réinitialiser le mot de passe de votre compte ({email}) sur {project}. Pour en choisir un nouveau, ouvrez ce lien :\n\n"
                . "{link}\n\n"
                . "Le lien fonctionne une seule fois, pendant 24 heures. Si vous ne l’avez pas demandé, vous pouvez ignorer cet e-mail : votre mot de passe ne change pas.\n",
        ],
        'it' => [
            'subject' => 'Reimposta la password di {project}',
            'text' => "Ciao{name},\n\n"
                . "Qualcuno ha chiesto di reimpostare la password del tuo account ({email}) su {project}. Per sceglierne una nuova, apri questo link:\n\n"
                . "{link}\n\n"
                . "Il link funziona una sola volta, per 24 ore. Se non l’hai chiesto tu, puoi ignorare questa email: la tua password resta invariata.\n",
        ],
        'de' => [
            'subject' => 'Setze dein Passwort für {project} zurück',
            'text' => "Hallo{name},\n\n"
                . "jemand möchte das Passwort deines Kontos ({email}) bei {project} zurücksetzen. Um ein neues Passwort zu wählen, öffne diesen Link:\n\n"
                . "{link}\n\n"
                . "Der Link funktioniert nur einmal und ist 24 Stunden gültig. Wenn du das nicht angefordert hast, kannst du diese E-Mail ignorieren: Dein Passwort bleibt unverändert.\n",
        ],
        'pt' => [
            'subject' => 'Redefina a palavra-passe de {project}',
            'text' => "Olá{name},\n\n"
                . "Alguém pediu para redefinir a palavra-passe da sua conta ({email}) em {project}. Para escolher uma nova, abra esta ligação:\n\n"
                . "{link}\n\n"
                . "A ligação funciona uma única vez, durante 24 horas. Se não foi você que a pediu, pode ignorar este email: a sua palavra-passe mantém-se.\n",
        ],
    ];

    private const array TEST = [
        'en' => [
            'subject' => 'Test email from {project}',
            'text' => "This is a test email from {project}, sent from Settings › Email.\n\nIf you are reading it, this installation can send email.\n",
        ],
        'ca' => [
            'subject' => 'Correu de prova de {project}',
            'text' => "Aquest és un correu de prova de {project}, enviat des de Configuració › Correu electrònic.\n\nSi el llegeixes, aquesta instal·lació pot enviar correus.\n",
        ],
        'es' => [
            'subject' => 'Correo de prueba de {project}',
            'text' => "Este es un correo de prueba de {project}, enviado desde Configuración › Correo electrónico.\n\nSi lo estás leyendo, esta instalación puede enviar correos.\n",
        ],
        'fr' => [
            'subject' => 'E-mail de test de {project}',
            'text' => "Ceci est un e-mail de test de {project}, envoyé depuis Paramètres › E-mail.\n\nSi vous le lisez, cette installation peut envoyer des e-mails.\n",
        ],
        'it' => [
            'subject' => 'Email di prova da {project}',
            'text' => "Questa è un’email di prova da {project}, inviata da Impostazioni › Email.\n\nSe la stai leggendo, questa installazione può inviare email.\n",
        ],
        'de' => [
            'subject' => 'Test-E-Mail von {project}',
            'text' => "Dies ist eine Test-E-Mail von {project}, gesendet unter Einstellungen › E-Mail.\n\nWenn du sie liest, kann diese Installation E-Mails senden.\n",
        ],
        'pt' => [
            'subject' => 'Email de teste de {project}',
            'text' => "Este é um email de teste de {project}, enviado a partir de Definições › Email.\n\nSe o está a ler, esta instalação consegue enviar emails.\n",
        ],
    ];

    /**
     * The first of the languages given that emails are written in, else
     * the fallback.
     */
    public static function locale(?string ...$candidates): string
    {
        foreach ($candidates as $candidate) {
            if ($candidate !== null && in_array($candidate, self::LOCALES, true)) {
                return $candidate;
            }
        }

        return self::LOCALES[0];
    }

    /**
     * The subject and text of the email with a password reset link.
     *
     * @return array{0: string, 1: string}
     */
    public static function passwordReset(string $locale, string $name, string $email, string $project, string $link): array
    {
        $locale = self::locale($locale);

        return self::fill(self::PASSWORD_RESET[$locale], [
            // "Hello Ada," or "Bonjour Ada,"; "Hola, Ada:" or "Olá, Ada,".
            '{name}' => $name === '' ? '' : (in_array($locale, self::COMMA_BEFORE_NAME, true) ? ', ' : ' ') . $name,
            '{email}' => $email,
            '{project}' => $project,
            '{link}' => $link,
        ]);
    }

    /**
     * The subject and text of the test email of Settings › Email.
     *
     * @return array{0: string, 1: string}
     */
    public static function test(string $locale, string $project): array
    {
        return self::fill(self::TEST[self::locale($locale)], ['{project}' => $project]);
    }

    /**
     * @param  array{subject: string, text: string}  $texts
     * @param  array<string, string>  $values
     * @return array{0: string, 1: string}
     */
    private static function fill(array $texts, array $values): array
    {
        return [strtr($texts['subject'], $values), strtr($texts['text'], $values)];
    }
}
