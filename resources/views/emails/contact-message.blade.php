<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>New Contact Us Submission</title>
    <style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
            background-color: #0f172a;
            color: #f8fafc;
            margin: 0;
            padding: 24px 12px;
        }
        .container {
            max-width: 600px;
            margin: 0 auto;
            background-color: #1e293b;
            border: 1px solid #334155;
            border-radius: 16px;
            overflow: hidden;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.4);
        }
        .header {
            background: linear-gradient(135deg, #0284c7 0%, #0369a1 100%);
            padding: 24px 28px;
            text-align: left;
        }
        .header h1 {
            color: #ffffff;
            font-size: 20px;
            margin: 0 0 4px 0;
            font-weight: 700;
        }
        .header p {
            color: #bae6fd;
            font-size: 13px;
            margin: 0;
        }
        .content {
            padding: 28px;
        }
        .field-group {
            margin-bottom: 20px;
        }
        .field-label {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: #94a3b8;
            margin-bottom: 6px;
        }
        .field-value {
            font-size: 15px;
            color: #f1f5f9;
            background-color: #0f172a;
            border: 1px solid #334155;
            border-radius: 8px;
            padding: 12px 14px;
            word-break: break-word;
        }
        .message-box {
            font-size: 14px;
            line-height: 1.6;
            white-space: pre-wrap;
            color: #e2e8f0;
            background-color: #0f172a;
            border: 1px solid #334155;
            border-radius: 8px;
            padding: 16px;
            word-break: break-word;
        }
        .footer {
            background-color: #0f172a;
            border-top: 1px solid #334155;
            padding: 16px 28px;
            font-size: 12px;
            color: #64748b;
            text-align: center;
        }
        .footer a {
            color: #38bdf8;
            text-decoration: none;
        }
        .meta-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 20px;
        }
        .meta-table td {
            padding: 6px 0;
            font-size: 14px;
            vertical-align: top;
        }
        .meta-table .label {
            width: 120px;
            color: #94a3b8;
            font-weight: 600;
            font-size: 13px;
        }
        .meta-table .val {
            color: #f8fafc;
        }
        .reply-btn {
            display: inline-block;
            background: linear-gradient(135deg, #0ea5e9 0%, #2563eb 100%);
            color: #ffffff !important;
            text-decoration: none;
            padding: 10px 20px;
            border-radius: 8px;
            font-weight: 600;
            font-size: 13px;
            margin-top: 10px;
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>HorizonDownload Support Notification</h1>
            <p>A user submitted a new message through the Contact Us form.</p>
        </div>

        <div class="content">
            <table class="meta-table">
                <tr>
                    <td class="label">User Name:</td>
                    <td class="val"><strong>{{ $name }}</strong></td>
                </tr>
                <tr>
                    <td class="label">User Email:</td>
                    <td class="val"><a href="mailto:{{ $email }}" style="color: #38bdf8; text-decoration: none;">{{ $email }}</a></td>
                </tr>
                <tr>
                    <td class="label">Topic / Subject:</td>
                    <td class="val"><strong>{{ $subject }}</strong></td>
                </tr>
                <tr>
                    <td class="label">Submitted At:</td>
                    <td class="val">{{ $submittedAt }}</td>
                </tr>
            </table>

            <div class="field-group">
                <div class="field-label">Message Content</div>
                <div class="message-box">{{ $messageContent }}</div>
            </div>

            <div style="text-align: center; margin-top: 24px;">
                <a href="mailto:{{ $email }}?subject=Re: {{ rawurlencode($subject) }}" class="reply-btn">
                    Reply Directly to {{ $name }}
                </a>
            </div>
        </div>

        <div class="footer">
            Sent automatically by <strong>HorizonDownload</strong> &bull; Receiver: <a href="mailto:ivanleedorillo@gmail.com">ivanleedorillo@gmail.com</a>
        </div>
    </div>
</body>
</html>
