<?php
declare(strict_types=1);

/**
 * Minimal SMTP client (no composer deps): AUTH LOGIN, STARTTLS/TLS,
 * attachments. When EMAIL_MODE=log (or no host configured) messages are
 * written as .eml files under data/emails/ so everything is testable on
 * XAMPP before real SMTP credentials exist.
 */
final class Mailer
{
    public function __construct(private array $emailConfig, private array $env, private string $dataDir) {}

    public function send(string $to, string $subject, string $textBody, array $attachments = []): array
    {
        $mode = $this->emailConfig['mode'] ?? 'log';
        $host = trim($this->env['SMTP_HOST'] ?? '');
        if ($mode === 'log' || $host === '') {
            return $this->writeEml($to, $subject, $textBody, $attachments);
        }
        return $this->sendSmtp($to, $subject, $textBody, $attachments);
    }

    private function fromAddress(): string
    {
        $from = trim($this->env['SMTP_FROM'] ?? '');
        if ($from === '') $from = 'no-reply@localhost';
        $name = trim($this->env['SMTP_FROM_NAME'] ?? 'SMS Hub');
        return $name !== '' ? $name . ' <' . $from . '>' : $from;
    }

    private function bareFrom(): string
    {
        $from = trim($this->env['SMTP_FROM'] ?? '');
        return $from !== '' ? $from : 'no-reply@localhost';
    }

    private function buildMessage(string $to, string $subject, string $textBody, array $attachments, string $mimeBoundary): string
    {
        $headers = [
            'From: ' . $this->fromAddress(),
            'To: ' . $to,
            'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
            'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
            'MIME-Version: 1.0',
        ];
        if (!$attachments) {
            $headers[] = 'Content-Type: text/plain; charset=UTF-8';
            $headers[] = 'Content-Transfer-Encoding: base64';
            return implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($textBody));
        }
        $headers[] = 'Content-Type: multipart/mixed; boundary="' . $mimeBoundary . '"';
        $msg = implode("\r\n", $headers) . "\r\n\r\n";
        $msg .= "--{$mimeBoundary}\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($textBody)) . "\r\n";
        foreach ($attachments as $att) {
            $name = basename((string)($att['name'] ?? 'attachment'));
            $mime = (string)($att['mime'] ?? 'application/octet-stream');
            $bytes = (string)($att['bytes'] ?? '');
            $msg .= "--{$mimeBoundary}\r\nContent-Type: {$mime}; name=\"{$name}\"\r\n"
                . "Content-Transfer-Encoding: base64\r\n"
                . "Content-Disposition: attachment; filename=\"{$name}\"\r\n\r\n"
                . chunk_split(base64_encode($bytes)) . "\r\n";
        }
        $msg .= "--{$mimeBoundary}--\r\n";
        return $msg;
    }

    private function writeEml(string $to, string $subject, string $textBody, array $attachments): array
    {
        $dir = $this->dataDir . '/emails';
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        $boundary = '=_' . bin2hex(random_bytes(8));
        $msg = $this->buildMessage($to, $subject, $textBody, $attachments, $boundary);
        $file = $dir . '/' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(4)) . '.eml';
        file_put_contents($file, $msg);
        return ['ok' => true, 'via' => 'log', 'file' => basename($file)];
    }

    private function smtpSay($sock, string $cmd): string
    {
        fwrite($sock, $cmd . "\r\n");
        $resp = '';
        stream_set_timeout($sock, 15);
        while (!feof($sock)) {
            $line = fgets($sock, 515);
            if ($line === false) break;
            $resp .= $line;
            if (isset($line[3]) && $line[3] === ' ') break;
            if (strlen($line) < 4) break;
        }
        return $resp;
    }

    private function expectCode(string $resp, int $code, string $what): void
    {
        if ((int)substr($resp, 0, 3) !== $code) {
            throw new RuntimeException("SMTP {$what} failed (expected {$code}): " . trim(Util::redactText($resp)));
        }
    }

    private function sendSmtp(string $to, string $subject, string $textBody, array $attachments): array
    {
        $host = trim($this->env['SMTP_HOST']);
        $port = (int)($this->env['SMTP_PORT'] ?? 587);
        $enc = strtolower(trim($this->env['SMTP_ENCRYPTION'] ?? 'tls'));
        $transport = $enc === 'ssl' ? 'ssl' : 'tcp';
        $sock = @stream_socket_client("{$transport}://{$host}:{$port}", $errno, $errstr, 15);
        if (!$sock) throw new RuntimeException("Could not connect to the mail server ({$host}:{$port}): {$errstr}");
        try {
            stream_set_timeout($sock, 15);
            $greeting = $this->readResp($sock);
            $this->expectCode($greeting, 220, 'greeting');
            $heloHost = parse_url($_SERVER['HTTP_HOST'] ?? 'localhost', PHP_URL_HOST) ?: 'localhost';
            $this->expectCode($this->smtpSay($sock, "EHLO {$heloHost}"), 250, 'EHLO');
            if ($enc === 'tls') {
                $this->expectCode($this->smtpSay($sock, 'STARTTLS'), 220, 'STARTTLS');
                if (!stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new RuntimeException('Could not start TLS with the mail server.');
                }
                $this->expectCode($this->smtpSay($sock, "EHLO {$heloHost}"), 250, 'EHLO after TLS');
            }
            $user = trim($this->env['SMTP_USER'] ?? '');
            $pass = (string)($this->env['SMTP_PASS'] ?? '');
            if ($user !== '') {
                $this->expectCode($this->smtpSay($sock, 'AUTH LOGIN'), 334, 'AUTH LOGIN');
                $this->expectCode($this->smtpSay($sock, base64_encode($user)), 334, 'AUTH user');
                $this->expectCode($this->smtpSay($sock, base64_encode($pass)), 235, 'AUTH password');
            }
            $this->expectCode($this->smtpSay($sock, 'MAIL FROM: <' . $this->bareFrom() . '>'), 250, 'MAIL FROM');
            $this->expectCode($this->smtpSay($sock, 'RCPT TO: <' . $to . '>'), 250, 'RCPT TO');
            $this->expectCode($this->smtpSay($sock, 'DATA'), 354, 'DATA');
            $boundary = '=_' . bin2hex(random_bytes(8));
            $message = $this->buildMessage($to, $subject, $textBody, $attachments, $boundary);
            fwrite($sock, $message . "\r\n.\r\n");
            $this->expectCode($this->readResp($sock), 250, 'message body');
            $this->smtpSay($sock, 'QUIT');
        } finally {
            fclose($sock);
        }
        return ['ok' => true, 'via' => 'smtp'];
    }

    private function readResp($sock): string
    {
        $resp = '';
        stream_set_timeout($sock, 15);
        while (!feof($sock)) {
            $line = fgets($sock, 515);
            if ($line === false) break;
            $resp .= $line;
            if (isset($line[3]) && $line[3] === ' ') break;
        }
        return $resp;
    }
}
