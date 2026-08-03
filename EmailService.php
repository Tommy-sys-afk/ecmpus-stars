<?php
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;

require_once __DIR__ . '/vendor/phpmailer/src/Exception.php';
require_once __DIR__ . '/vendor/phpmailer/src/PHPMailer.php';
require_once __DIR__ . '/vendor/phpmailer/src/SMTP.php';

function sendEmail($to, $subject, $htmlBody, $plainTextBody = '', array $options = []) {
    $config = require __DIR__ . '/mail_config.php';
    $mail = new PHPMailer(true);

    try {
        $mail->isSMTP();
        $mail->Host = $config['host'];
        $mail->SMTPAuth = true;
        $mail->Username = $config['username'];
        $mail->Password = $config['password'];
        $mail->Port = intval($config['port']);
        $mail->CharSet = 'UTF-8';
        $mail->Encoding = 'base64';
        $mail->SMTPDebug = SMTP::DEBUG_CONNECTION;
        $mail->Debugoutput = static function ($message, $level) {
            error_log("PHPMailer SMTP debug [$level]: $message");
        };

        if (strtolower((string)$config['encryption']) === 'tls') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        } elseif (strtolower((string)$config['encryption']) === 'ssl') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        }

        $mail->setFrom($config['from_address'], $config['from_name']);

        $replyTo = $options['reply_to'] ?? null;
        if (is_array($replyTo) && !empty($replyTo['email'])) {
            $mail->addReplyTo($replyTo['email'], $replyTo['name'] ?? $config['from_name']);
        } elseif (is_string($replyTo) && $replyTo !== '') {
            $mail->addReplyTo($replyTo, $config['from_name']);
        } else {
            $mail->addReplyTo($config['from_address'], $config['from_name']);
        }

        foreach ((array)$to as $recipient) {
            if (is_array($recipient)) {
                $mail->addAddress($recipient['email'] ?? '', $recipient['name'] ?? '');
            } else {
                $mail->addAddress($recipient);
            }
        }

        foreach (($options['cc'] ?? []) as $recipient) {
            if (is_array($recipient)) {
                $mail->addCC($recipient['email'] ?? '', $recipient['name'] ?? '');
            } else {
                $mail->addCC($recipient);
            }
        }

        foreach (($options['bcc'] ?? []) as $recipient) {
            if (is_array($recipient)) {
                $mail->addBCC($recipient['email'] ?? '', $recipient['name'] ?? '');
            } else {
                $mail->addBCC($recipient);
            }
        }

        foreach (($options['attachments'] ?? []) as $attachment) {
            $data = $attachment['data'] ?? null;
            $path = $attachment['path'] ?? null;
            $filename = $attachment['filename'] ?? basename((string)$path);
            $encoding = $attachment['encoding'] ?? PHPMailer::ENCODING_BASE64;
            $mime = $attachment['mime'] ?? 'application/octet-stream';

            if ($data !== null) {
                $mail->addStringAttachment($data, $filename, $encoding, $mime);
            } elseif ($path) {
                $mail->addAttachment($path, $filename, $encoding, $mime);
            }
        }

        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $htmlBody;
        $mail->AltBody = $plainTextBody !== '' ? $plainTextBody : trim(strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $htmlBody)));

        return $mail->send();
    } catch (PHPMailerException $e) {
        error_log('PHPMailer failed: ' . $e->getMessage() . ' | MailerError: ' . $mail->ErrorInfo);
        return false;
    } catch (Throwable $e) {
        error_log('Email service failed: ' . $e->getMessage());
        return false;
    }
}
