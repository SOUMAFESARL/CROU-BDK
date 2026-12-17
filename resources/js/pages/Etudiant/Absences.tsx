import { Plus } from 'lucide-react';
import { useState } from 'react';
import { AbsencesEtudiant, type AbsenceProps } from '@/components/etudiant/absences';
import { ICON } from '@/components/layout/app-sidebar';
import { EtudiantLayout } from '@/components/layout/etudiant-layout';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';

/** Page « Autorisation d'absence » de l'espace étudiant (App\Services\EtudiantAbsences). */
export default function Absences(props: AbsenceProps) {
    const [nouvelle, setNouvelle] = useState(false);

    return (
        <EtudiantLayout title="Autorisation d’absence">
            <header className="mb-5 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <h1 className="page-title text-xl font-medium text-gray-900">Autorisation d’absence</h1>
                <Button onClick={() => setNouvelle(true)} disabled={!props.formulaire} className="w-full font-medium sm:w-auto">
                    <Plus {...ICON} />
                    Nouvelle demande
                </Button>
            </header>
            <Separator className="mb-5" />
            <section aria-label="Demandes d’autorisation d’absence" className="rounded-brand border bg-white p-4 md:p-5">
                <AbsencesEtudiant absence={props} nouvelle={nouvelle} onNouvelle={setNouvelle} />
            </section>
        </EtudiantLayout>
    );
}
