<?php
// backend/login/sendRegistrationCodeEmail.php
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

$phpmailer_base = dirname(__DIR__) . '/PHPMailer/src';
require_once $phpmailer_base . '/Exception.php';
require_once $phpmailer_base . '/PHPMailer.php';
require_once $phpmailer_base . '/SMTP.php';

/**
 * Sends a 6-digit registration verification code via PHPMailer and Gmail SMTP.
 */
function sendRegistrationCodeEmail(string $recipientEmail, string $fullName, string $verificationCode): bool
{
    $senderEmail = 'comediacloue@gmail.com';
    $appPassword = 'tjjgdacskbvteeuq';
    $logoPath    = dirname(__DIR__, 2) . '/frontend/assets/images/OLFU LOGO.png';

    $safeRecipientName = trim($fullName) !== '' ? trim($fullName) : 'Student';
    $safeCodeStr       = preg_replace('/[^0-9]/', '', $verificationCode);

    if (strlen($safeCodeStr) !== 6) {
        return false;
    }

    $mail = new PHPMailer(true);

    try {
        $mail->isSMTP();
        $mail->Host       = 'smtp.gmail.com';
        $mail->SMTPAuth   = true;
        $mail->Username   = $senderEmail;
        $mail->Password   = $appPassword;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = 587;
        $mail->CharSet    = 'UTF-8';

        $mail->setFrom($senderEmail, 'OLFU Antipolo Lost & Found Desk');
        $mail->addAddress($recipientEmail, $safeRecipientName);

        $hasLogo = is_file($logoPath);
        if ($hasLogo) {
            $mail->addEmbeddedImage($logoPath, 'olfu_logo', 'olfu_logo.png');
        }

        $logoCell = $hasLogo
            ? "<td valign='middle' style='padding-right:12px;'>
                   <img src='cid:olfu_logo' alt='OLFU Logo' width='46' height='46' style='display:block;width:46px;height:46px;object-fit:contain;background:#ffffff;border-radius:50%;padding:4px;border:2px solid #f4c430;'>
               </td>"
            : "";

        $safeName = htmlspecialchars($safeRecipientName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeCode = htmlspecialchars($safeCodeStr, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $mail->isHTML(true);
        $mail->Subject = "[OLFU Lost & Found] Your Account Verification Code: {$safeCodeStr}";
        $mail->Body    = "
            <table role='presentation' width='100%' cellpadding='0' cellspacing='0' border='0' style='background:#f1f5f9;padding:24px 12px;font-family:Georgia,\"Times New Roman\",serif;'>
                <tr>
                    <td align='center'>
                        <table role='presentation' width='100%' cellpadding='0' cellspacing='0' border='0' style='max-width:580px;background:#ffffff;border:1px solid #e2e8f0;border-radius:14px;overflow:hidden;box-shadow:0 6px 20px rgba(0,0,0,0.06);'>
                            <tr>
                                <td align='center' style='background:linear-gradient(135deg,#005a36,#003d24);padding:20px 22px;'>
                                    <table role='presentation' cellpadding='0' cellspacing='0' border='0' align='center'>
                                        <tr>
                                            {$logoCell}
                                            <td valign='middle' align='left' style='color:#ffffff;'>
                                                <div style='font-family:Georgia,\"Times New Roman\",serif;font-size:16px;font-weight:700;letter-spacing:0.6px;line-height:1.25;text-transform:uppercase;'>Our Lady of Fatima University</div>
                                                <div style='font-family:Segoe UI,Arial,sans-serif;font-size:11px;color:#f4c430;font-weight:700;letter-spacing:0.9px;text-transform:uppercase;margin-top:3px;'>Antipolo Campus &bull; Lost &amp; Found Portal</div>
                                            </td>
                                        </tr>
                                    </table>
                                </td>
                            </tr>

                            <tr>
                                <td style='padding:24px 22px;color:#1e293b;font-family:Segoe UI,Arial,sans-serif;font-size:14px;line-height:1.65;text-align:left;'>
                                    <p style='margin-top:0;'>Hi <strong>{$safeName}</strong>,</p>
                                    <p style='margin-bottom:16px;'>Thank you for registering an account on the <strong>OLFU Antipolo Lost &amp; Found Portal</strong>. Enter the 6-digit verification code below to complete your account setup:</p>

                                    <div style='background:#f8fafc;border:1px solid #e2e8f0;border-left:4px solid #005a36;border-radius:8px;padding:16px;margin:16px 0;text-align:center;'>
                                        <div style='font-size:12px;text-transform:uppercase;letter-spacing:0.8px;color:#64748b;font-weight:700;margin-bottom:6px;'>Verification Code</div>
                                        <div style='font-family:Consolas,Monaco,monospace;font-size:28px;font-weight:800;letter-spacing:8px;color:#005a36;'>{$safeCode}</div>
                                        <div style='font-size:12px;color:#64748b;margin-top:8px;'>Valid for <strong>10 minutes</strong>. Do not share this code with anyone.</div>
                                    </div>

                                    <p style='font-size:12px;color:#64748b;margin-bottom:0;padding-top:12px;border-top:1px solid #f1f5f9;'>
                                        This is an automated verification email from the Our Lady of Fatima University - Antipolo Lost &amp; Found Portal. If you did not request this code, you can ignore this email.
                                    </p>
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>
            </table>
        ";

        $mail->AltBody = "Hi {$safeRecipientName}, your OLFU Lost & Found verification code is {$safeCodeStr}. It expires in 10 minutes.";

        $mail->send();
        return true;
    } catch (Exception $e) {
        error_log("Registration Verification Mailer Error: " . $mail->ErrorInfo);
        return false;
    }
}