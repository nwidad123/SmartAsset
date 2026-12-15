<?php

// Include the PHPMailer library files
require __DIR__ . '/PHPMailer/Exception.php';
require __DIR__ . '/PHPMailer/PHPMailer.php';
require __DIR__ . '/PHPMailer/SMTP.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

function sendSystemMail($toEmail, $toName, $subject, $htmlBody) {

    // Read SMTP settings from the container environment
    $smtpHost = getenv('SMTP_HOST') ?: 'sandbox.smtp.mailtrap.io';
    $smtpPort = getenv('SMTP_PORT') ?: 2525;
    $smtpUser = getenv('SMTP_USER') ?: '';
    $smtpPass = getenv('SMTP_PASSWORD') ?: '';

    $cloud=getenv('ENV_MODE')==='CLOUD';
    if ($cloud) {
        $settings=json_decode(getenv('MAIL_CONFIG')?:'{}',true);
        if (empty($settings['sender']) || empty($settings['password'])) return false;
        $smtpHost='smtp.gmail.com';
        $smtpPort=587;
        $smtpUser=$settings['sender'];
        $smtpPass=$settings['password'];
    }
    $mail = new PHPMailer(true);

    try {
        // Configure the SMTP server
        $mail->isSMTP();
        if ($cloud) $mail->SMTPSecure=PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Timeout=15;
        $mail->Host = $smtpHost;
        $mail->SMTPAuth = $smtpUser !== '';
        $mail->CharSet = 'UTF-8';
        $mail->Username = $smtpUser;
        $mail->Password = $smtpPass;
        $mail->Port = $smtpPort;

        // Configure the sender and recipient
        $mail->setFrom(
            $cloud ? $smtpUser : 'noreply@dockerlab.local',
            'Smart Asset'
        );

        $mail->addAddress($toEmail, $toName);

        // Configure the email content
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $htmlBody;

        // Send the message
        $mail->send();

        return true;

    } catch (Exception $e) {

        // Record errors if sending fails
        error_log("SMTP delivery failed");

        return false;
    }
}
?>