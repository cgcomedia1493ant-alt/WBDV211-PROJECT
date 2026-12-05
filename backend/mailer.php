<?php
// backend/mailer.php
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/PHPMailer/src/Exception.php';
require_once __DIR__ . '/PHPMailer/src/PHPMailer.php';
require_once __DIR__ . '/PHPMailer/src/SMTP.php';

/**
 * Sends an automated email update via Gmail SMTP and PHPMailer.
 */
function sendClaimUpdateEmail($recipientEmail, $studentName, $itemName, $statusTitle, $messageBody) {
    $senderEmail = 'comediacloue@gmail.com';
    $appPassword = 'tjjgdacskbvteeuq';
    $logoPath    = dirname(__DIR__) . '/frontend/assets/images/OLFU LOGO.png';

    $mail = new PHPMailer(true);

    try {
        // Gmail SMTP setup
        $mail->isSMTP();
        $mail->Host       = 'smtp.gmail.com';
        $mail->SMTPAuth   = true;
        $mail->Username   = $senderEmail;
        $mail->Password   = $appPassword;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = 587;
        $mail->CharSet    = 'UTF-8';

        // Sender & Recipient
        $mail->setFrom($senderEmail, 'OLFU Antipolo Lost & Found Desk');
        $mail->addAddress($recipientEmail, $studentName);

        // Embed OLFU logo if the file exists
        $hasLogo = is_file($logoPath);
        if ($hasLogo) {
            $mail->addEmbeddedImage($logoPath, 'olfu_logo', 'olfu_logo.png');
        }

        $logoCell = $hasLogo
            ? "<td valign='middle' style='padding-right:12px;'>
                   <img src='cid:olfu_logo' alt='OLFU Logo' width='46' height='46' style='display:block;width:46px;height:46px;object-fit:contain;background:#ffffff;border-radius:50%;padding:4px;border:2px solid #f4c430;'>
               </td>"
            : "";

        $safeName   = htmlspecialchars($studentName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeItem   = htmlspecialchars($itemName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeStatus = htmlspecialchars($statusTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        // Email Subject & HTML Body
        $mail->isHTML(true);
        $mail->Subject = "[OLFU Lost & Found] {$statusTitle}: {$itemName}";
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
                                    <div style='margin-bottom:18px;'>{$messageBody}</div>

                                    <div style='background:#f8fafc;border:1px solid #e2e8f0;border-left:4px solid #f4c430;border-radius:8px;padding:14px 16px;margin:16px 0;'>
                                        <div style='margin-bottom:6px;'><strong style='color:#005a36;'>Item:</strong> {$safeItem}</div>
                                        <div>
                                            <strong style='color:#005a36;'>Current Status:</strong>
                                            <span style='display:inline-block;background:#fef3c7;color:#92400e;font-weight:700;font-size:12px;padding:2px 10px;border-radius:999px;margin-left:4px;'>{$safeStatus}</span>
                                        </div>
                                    </div>

                                    <p style='font-size:12px;color:#64748b;margin-bottom:0;padding-top:12px;border-top:1px solid #f1f5f9;'>
                                        This is an automated notification from the Our Lady of Fatima University - Antipolo Lost &amp; Found Portal. For assistance, visit the Campus Security Desk.
                                    </p>
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>
            </table>
        ";

        $cleanPlainBody = trim(preg_replace('/\s+/', ' ', strip_tags(str_replace(['<br>', '<br/>', '<br />'], ' ', $messageBody))));
        $mail->AltBody = "Hi {$studentName}, {$cleanPlainBody} | Item: {$itemName} | Status: {$statusTitle}";

        $mail->send();
        return true;
    } catch (Exception $e) {
        error_log("Mailer Error: " . $mail->ErrorInfo);
        return false;
    }
}