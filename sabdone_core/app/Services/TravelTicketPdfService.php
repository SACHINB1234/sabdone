<?php

namespace App\Services;

use App\Models\Booking;

class TravelTicketPdfService
{
    public function render(Booking $booking): string
    {
        $details = $booking->details ?? [];
        $passengers = match ($booking->type) {
            'flight' => collect($details['travelers'] ?? [])
                ->map(fn (array $traveler) => trim(($traveler['name']['firstName'] ?? '').' '.($traveler['name']['lastName'] ?? '')))
                ->filter()->all(),
            'rail' => collect($details['request']['passengers'] ?? [])
                ->pluck('name')->filter()->all(),
            'bus' => array_filter([(string) ($details['passenger_name'] ?? '')]),
            default => [],
        };
        $lines = [
            'SabDone E-Ticket',
            'Booking reference: '.$booking->reference,
            'Journey: '.$booking->title,
            'Provider: '.strtoupper($booking->type),
            'PNR: '.$booking->pnr,
            'Travel date: '.$booking->travel_at?->format('d M Y H:i'),
            'Passengers: '.implode(', ', $passengers),
            'Amount paid: '.$booking->currency.' '.number_format((float) $booking->total_amount, 2),
            'Keep this ticket and a valid government ID available for your journey.',
        ];
        $commands = "BT\n/F1 18 Tf\n50 790 Td\n(".$this->pdfText(array_shift($lines)).") Tj\n/F1 11 Tf\n";
        foreach ($lines as $line) {
            $commands .= "0 -32 Td\n(".$this->pdfText($line).") Tj\n";
        }
        $commands .= 'ET';

        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            '<< /Length '.strlen($commands)." >>\nstream\n".$commands."\nendstream",
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n".$object."\nendobj\n";
        }
        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach (array_slice($offsets, 1) as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        $pdf .= "trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n".$xrefOffset."\n%%EOF";

        return $pdf;
    }

    private function pdfText(string $text): string
    {
        $text = preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '';

        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    }
}
