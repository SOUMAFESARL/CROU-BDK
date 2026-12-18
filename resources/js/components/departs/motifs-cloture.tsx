import { zodResolver } from '@hookform/resolvers/zod';
import { ListChecks, Pencil, Plus, Trash2 } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { useForm, type Path } from 'react-hook-form';
import type { DataTableColumn } from '@/components/data-table/data-table';
import { RowAction, RowActions } from '@/components/data-table/row-action';
import { SimpleTable } from '@/components/data-table/simple-table';
import { ConfirmDialog } from '@/components/feedback/confirm-dialog';
import { ICON } from '@/components/layout/app-sidebar';
import { ChampRecherche, ErreurGenerale, PiedAssistant, Recap, useAssistant } from '@/components/parametrage-hebergement/shared';
import { repartirErreurs } from '@/components/vie-residentielle/shared';
import { Button } from '@/components/ui/button';
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { KpiFilters } from '@/components/ui/kpi-filters';
import { Stepper } from '@/components/ui/stepper';
import { Textarea } from '@/components/ui/textarea';
import { envoyer } from '@/lib/inertia-form';
import { dateFr, nombre } from '@/lib/text';
import { motifClotureSchema, suppressionMotifClotureSchema, type MotifClotureValeurs, type SuppressionMotifCloture } from '@/schemas/departs';

/** Motif de clôture (`DepartureSettingController::motifs`). */
export type MotifCloture = {
    id: string;
    libelle: string;
    /** Demandes de sortie enregistrées avec ce motif. */
    utilisations: number;
    updated_at: string | null;
    urls: { update: string | null; destroy: string | null };
};

const sansAccents = (texte: string) => texte.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

/**
 * Onglet « Motifs de clôture » : motifs proposés dans « Libérer chambre » (page des départs).
 * Un motif saisi librement à ce niveau est ajouté automatiquement à la liste.
 */
export function MotifsCloture({ motifs, urlAjout }: { motifs: MotifCloture[]; urlAjout: string | null }) {
    const [recherche, setRecherche] = useState('');
    const [edition, setEdition] = useState<MotifCloture | 'nouveau' | null>(null);
    const [suppression, setSuppression] = useState<MotifCloture | null>(null);

    const lignes = useMemo(() => {
        const q = sansAccents(recherche.trim());
        return q ? motifs.filter((m) => sansAccents(m.libelle).includes(q)) : motifs;
    }, [motifs, recherche]);
    const utilises = motifs.filter((m) => m.utilisations > 0).length;

    const colonnes: DataTableColumn<MotifCloture>[] = [
        { key: 'libelle', header: 'Motif', cell: (m) => <span className="font-medium text-gray-900">{m.libelle}</span> },
        {
            key: 'utilisations',
            header: 'Demandes de sortie',
            className: 'whitespace-nowrap text-sm',
            cell: (m) => (m.utilisations > 0 ? <span className="text-gray-900">{nombre(m.utilisations)}</span> : <span className="text-muted">Aucune</span>),
        },
        {
            key: 'updated_at',
            header: 'Modifié le',
            className: 'whitespace-nowrap text-sm text-muted',
            cell: (m) => (m.updated_at ? dateFr(m.updated_at) : '—'),
        },
        {
            key: 'actions',
            header: <span className="sr-only">Actions</span>,
            className: 'text-right',
            cell: (m) => (
                <RowActions>
                    {m.urls.update && <RowAction label="Modifier" icon={Pencil} tone="edit" onClick={() => setEdition(m)} />}
                    {m.urls.destroy && <RowAction label="Supprimer" icon={Trash2} tone="danger" onClick={() => setSuppression(m)} />}
                </RowActions>
            ),
        },
    ];

    return (
        <div className="space-y-4">
            <KpiFilters
                label="Indicateurs : motifs de clôture"
                className="xl:grid-cols-3"
                items={[
                    { key: 'total', label: 'Motifs enregistrés', value: nombre(motifs.length), tone: 'green' },
                    { key: 'utilises', label: 'Utilisés dans une demande de sortie', value: nombre(utilises), tone: 'blue' },
                    { key: 'inutilises', label: 'Jamais utilisés', value: nombre(motifs.length - utilises), tone: 'neutral' },
                ]}
            />

            <div className="overflow-hidden rounded-brand border bg-white">
                <div className="flex flex-col gap-3 border-b p-4 sm:flex-row sm:items-center">
                    <ChampRecherche value={recherche} onChange={setRecherche} placeholder="Rechercher un motif" />
                    <span className="text-sm text-muted sm:ml-auto">{nombre(lignes.length)} résultat(s)</span>
                    {urlAjout && (
                        <Button size="sm" className="h-10" onClick={() => setEdition('nouveau')}>
                            <Plus {...ICON} aria-hidden /> Ajouter un motif
                        </Button>
                    )}
                </div>
                <SimpleTable
                    columns={colonnes}
                    rows={lignes}
                    rowKey={(m) => m.id}
                    emptyMessage={
                        <span className="flex flex-col items-center gap-2">
                            <span className="text-gray-400" aria-hidden>
                                <ListChecks {...ICON} />
                            </span>
                            {recherche.trim() ? 'Aucun motif pour cette recherche.' : 'Aucun motif de clôture enregistré.'}
                        </span>
                    }
                />
            </div>

            <Dialog open={edition !== null} onOpenChange={(ouvert) => !ouvert && setEdition(null)}>
                <DialogContent className="max-w-xl">
                    {edition !== null && (
                        <FormulaireMotif
                            key={edition === 'nouveau' ? 'nouveau' : edition.id}
                            motif={edition === 'nouveau' ? null : edition}
                            url={edition === 'nouveau' ? urlAjout : edition.urls.update}
                            onClose={() => setEdition(null)}
                        />
                    )}
                </DialogContent>
            </Dialog>

            <SupprimerMotifDialog motif={suppression} onClose={() => setSuppression(null)} />
        </div>
    );
}

/** Suppression d'un motif : le motif de la suppression est obligatoire et conservé en base avec son auteur. */
function SupprimerMotifDialog({ motif, onClose }: { motif: MotifCloture | null; onClose: () => void }) {
    const {
        register,
        handleSubmit,
        reset,
        setError,
        formState: { errors, isSubmitting },
    } = useForm<SuppressionMotifCloture>({ resolver: zodResolver(suppressionMotifClotureSchema), defaultValues: { motif_suppression: '' } });

    useEffect(() => {
        if (motif) reset({ motif_suppression: '' });
    }, [motif, reset]);

    const supprimer = handleSubmit(async (valeurs) => {
        if (!motif?.urls.destroy) return;
        await envoyer<SuppressionMotifCloture>(
            motif.urls.destroy,
            { motif_suppression: valeurs.motif_suppression.trim() },
            { method: 'delete', setError, champs: ['motif_suppression'], onSuccess: onClose },
        );
    });

    return (
        <ConfirmDialog
            open={motif !== null}
            onOpenChange={(ouvert) => !ouvert && !isSubmitting && onClose()}
            title={`Supprimer « ${motif?.libelle ?? ''} » ?`}
            description={
                motif && motif.utilisations > 0
                    ? `Ce motif ne sera plus proposé dans « Libérer chambre ». Les ${nombre(motif.utilisations)} demande(s) de sortie qui le portent le conservent.`
                    : 'Ce motif ne sera plus proposé dans « Libérer chambre ».'
            }
            confirmLabel="Supprimer"
            confirmIcon={<Trash2 className="size-4" aria-hidden />}
            onConfirm={() => void supprimer()}
            processing={isSubmitting}
            danger
        >
            <Field id="mc-motif-suppression" label="Motif de la suppression" required error={errors.motif_suppression?.message}>
                <Textarea
                    id="mc-motif-suppression"
                    rows={3}
                    maxLength={2000}
                    placeholder="Ex. : motif saisi en double."
                    invalid={!!errors.motif_suppression}
                    disabled={isSubmitting}
                    {...register('motif_suppression')}
                />
            </Field>
        </ConfirmDialog>
    );
}

const ETAPES = ['Informations', 'Vérification'];
const CHAMPS: Path<MotifClotureValeurs>[][] = [['libelle'], []];

/** Ajout / modification d'un motif en 2 étapes (saisie puis vérification). */
function FormulaireMotif({ motif, url, onClose }: { motif: MotifCloture | null; url: string | null; onClose: () => void }) {
    const [erreur, setErreur] = useState<string | null>(null);
    const {
        register,
        trigger,
        watch,
        setError,
        handleSubmit,
        formState: { errors, isSubmitting },
    } = useForm<MotifClotureValeurs>({
        resolver: zodResolver(motifClotureSchema),
        mode: 'onTouched',
        defaultValues: { libelle: motif?.libelle ?? '' },
    });
    const { etape, atteinte, aller, allerA, toutValider, derniere } = useAssistant<MotifClotureValeurs>(CHAMPS, trigger, motif !== null);
    const v = watch();
    const incomplet = v.libelle.trim() === '';

    const enregistrer = (valeurs: MotifClotureValeurs) =>
        envoyer<MotifClotureValeurs>(
            url!,
            { libelle: valeurs.libelle.trim() },
            {
                method: motif ? 'put' : 'post',
                onSuccess: onClose,
                onError: (erreurs) => setErreur(repartirErreurs(erreurs, CHAMPS, (champ, e) => setError(champ, e), aller)),
            },
        );

    return (
        <form
            noValidate
            className="flex min-h-0 flex-col"
            onSubmit={async (event) => {
                event.preventDefault();
                setErreur(null);
                if (!derniere) await allerA(etape + 1);
                else if (await toutValider()) await handleSubmit(enregistrer)();
            }}
        >
            <DialogHeader>
                <DialogTitle>{motif ? `Modifier « ${motif.libelle} »` : 'Ajouter un motif de clôture'}</DialogTitle>
                <DialogDescription>{`Étape ${etape + 1} sur ${ETAPES.length}`}</DialogDescription>
            </DialogHeader>
            <Stepper steps={ETAPES} current={etape} reached={atteinte} onStepClick={(index) => void allerA(index)} />
            <DialogBody className="space-y-4">
                <ErreurGenerale message={erreur} />
                {etape === 0 ? (
                    <Field id="mc-libelle" label="Libellé du motif" required error={errors.libelle?.message} hint="Le motif est proposé dans « Libérer chambre ». 100 caractères au maximum.">
                        <Input id="mc-libelle" maxLength={100} placeholder="Ex. : Travaux de rénovation" invalid={!!errors.libelle} autoFocus {...register('libelle')} />
                    </Field>
                ) : (
                    <Recap
                        lignes={[
                            { label: 'Libellé', valeur: v.libelle.trim() ? <span className="font-medium">{v.libelle.trim()}</span> : <span className="text-muted">—</span> },
                        ]}
                    />
                )}
            </DialogBody>
            <PiedAssistant
                etape={etape}
                derniere={derniere}
                envoi={isSubmitting}
                desactive={!url || incomplet}
                onAnnuler={onClose}
                onPrecedent={() => aller(etape - 1)}
                libelle={motif ? 'Enregistrer les modifications' : 'Ajouter'}
            />
        </form>
    );
}
