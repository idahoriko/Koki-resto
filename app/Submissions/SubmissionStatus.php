<?php

namespace App\Submissions;

enum SubmissionStatus: string
{
    case Held = 'held';         // ditahan, menunggu persetujuan back office
    case Pending = 'pending';   // antre untuk dikirim ke Odoo
    case Sending = 'sending';
    case Sent = 'sent';         // sudah menjadi dokumen Odoo
    case Failed = 'failed';     // gagal setelah semua percobaan; perlu dicek manusia
    case Rejected = 'rejected'; // ditolak back office, tidak dikirim
}
