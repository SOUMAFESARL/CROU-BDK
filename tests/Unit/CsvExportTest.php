<?php

namespace Tests\Unit;

use App\Support\CsvExport;
use Tests\TestCase;

class CsvExportTest extends TestCase
{
    public function test_le_fichier_est_lisible_dans_excel_en_francais(): void
    {
        $reponse = CsvExport::download('paiements.csv', ['N° Paiement', 'Résident', 'Montant', 'Date Échéance'], [
            ['PAY-1', 'Kouassi Aï', CsvExport::montant('15000.00'), '-'],
            ['PAY-2', '=HYPERLINK("http://exemple")', CsvExport::montant('2500.50'), '05/01/2027'],
        ]);

        ob_start();
        $reponse->sendContent();
        $contenu = ob_get_clean();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $contenu, 'BOM UTF-8 attendu pour Excel.');
        $this->assertSame([
            '"N° Paiement";Résident;Montant;"Date Échéance"',
            'PAY-1;"Kouassi Aï";15000;-',
            'PAY-2;"\'=HYPERLINK(""http://exemple"")";2500,5;05/01/2027',
        ], explode("\n", trim(substr($contenu, 3))));
        $this->assertSame('text/csv; charset=UTF-8', $reponse->headers->get('Content-Type'));
    }

    public function test_montant_avec_virgule_decimale(): void
    {
        $this->assertSame(['15000', '2500,5', '-1500,25', ''], [
            CsvExport::montant(15000), CsvExport::montant('2500.50'), CsvExport::montant(-1500.25), CsvExport::montant(null),
        ]);
    }
}
