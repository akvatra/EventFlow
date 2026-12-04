<?php

namespace App\Service;

use App\Entity\Registration;
use Dompdf\Dompdf;
use Dompdf\Options;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Writer\SvgWriter;
use Twig\Environment;

final class TicketPdfGenerator
{
    public function __construct(private readonly Environment $twig)
    {
    }

    public function generate(Registration $registration): string
    {
        $token = $registration->getTicketToken();
        if (null === $token) {
            throw new \LogicException('The registration has no ticket token.');
        }

        $qrCode = (new Builder(
            writer: new SvgWriter(),
            data: $token,
            size: 220,
            margin: 10,
        ))->build();

        $html = $this->twig->render('ticket/pdf.html.twig', [
            'event' => $registration->getEvent(),
            'email' => $registration->getUser()->getEmail(),
            'qrCode' => $qrCode->getDataUri(),
            'token' => $token,
        ]);
        $options = new Options();
        $options->setIsRemoteEnabled(false);
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->render();

        return $dompdf->output();
    }
}
