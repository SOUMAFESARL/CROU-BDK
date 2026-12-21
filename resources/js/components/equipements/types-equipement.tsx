import { zodResolver } from '@hookform/resolvers/zod';
import { Pencil, Plus, Tag, Trash2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useForm, type Path } from 'react-hook-form';
import { z } from 'zod';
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
import { nombre } from '@/lib/text';

/** Type d'équipement (`EquipementController::typesEquipement`). */
export type TypeEquipementLigne = {
    id: string;
    name: string;
    description: string | null;
    /** Équipements du catalogue de ce type (la suppression est alors refusée). */
    equipements: number;
    urls: { update: string | null; destroy: string | null };
};

/** `TypeEquipementController::store/update`. */
const typeSchema = z.object({
    name: z.string().trim().min(1, 'Renseignez le nom du type.').max(255, 'Le nom ne doit pas dépasser 255 caractères.'),
    description: z.string().trim().max(2000, 'La description ne doit pas dépasser 2 000 caractères.'),
});
type Valeurs = z.infer<typeof typeSchema>;

const sansAccents = (texte: string) =>
    texte
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase();

/**
 * Onglet « Types d'équipement » de « Gestion de stocks » : familles de matériel qui classent le catalogue.
 * Avec `ajout`, l'écran hôte affiche lui-même le bouton « Ajouter un type d'équipement » (ligne du titre) et pilote la fenêtre.
 */
export function TypesEquipement({
    types,
    urlAjout,
    ajout,
}: {
    types: TypeEquipementLigne[];
    urlAjout: string | null;
    ajout?: { ouvert: boolean; changer: (ouvert: boolean) => void };
}) {
    const [recherche, setRecherche] = useState('');
    const [editionLocale, setEdition] = useState<TypeEquipementLigne | 'nouveau' | null>(null);
    const edition = ajout?.ouvert ? 'nouveau' : editionLocale;
    const fermer = () => {
        setEdition(null);
        ajout?.changer(false);
    };
    const [suppression, setSuppression] = useState<TypeEquipementLigne | null>(null);
    const [suppressionEnCours, setSuppressionEnCours] = useState(false);

    const lignes = useMemo(() => {
        const q = sansAccents(recherche.trim());
        return q ? types.filter((t) => sansAccents(`${t.name} ${t.description ?? ''}`).includes(q)) : types;
    }, [types, recherche]);
    const utilises = types.filter((t) => t.equipements > 0).length;

    const supprimer = async () => {
        if (!suppression?.urls.destroy) return;
        setSuppressionEnCours(true);
        const ok = await envoyer(suppression.urls.destroy, {}, { method: 'delete' });
        setSuppressionEnCours(false);
        if (ok) setSuppression(null);
    };

    const colonnes: DataTableColumn<TypeEquipementLigne>[] = [
        { key: 'name', header: 'Type', cell: (t) => <span className="font-medium text-gray-900">{t.name}</span> },
        {
            key: 'description',
            header: 'Description',
            className: 'max-w-md',
            cell: (t) => (t.description ? <span className="line-clamp-2 text-muted">{t.description}</span> : <span className="text-gray-400">—</span>),
        },
        {
            key: 'equipements',
            header: 'Équipements',
            className: 'whitespace-nowrap text-sm',
            cell: (t) => (t.equipements > 0 ? <span className="text-gray-900">{nombre(t.equipements)}</span> : <span className="text-muted">Aucun</span>),
        },
        {
            key: 'actions',
            header: <span className="sr-only">Actions</span>,
            className: 'text-right',
            cell: (t) => (
                <RowActions>
                    {t.urls.update && <RowAction label="Modifier" icon={Pencil} tone="edit" onClick={() => setEdition(t)} />}
                    {t.urls.destroy && <RowAction label="Supprimer" icon={Trash2} tone="danger" onClick={() => setSuppression(t)} />}
                </RowActions>
            ),
        },
    ];

    return (
        <div className="space-y-4">
            <KpiFilters
                label="Indicateurs : types d’équipement"
                className="xl:grid-cols-3"
                items={[
                    { key: 'total', label: 'Types enregistrés', value: nombre(types.length), tone: 'green' },
                    { key: 'utilises', label: 'Utilisés dans le catalogue', value: nombre(utilises), tone: 'blue' },
                    { key: 'inutilises', label: 'Inutilisés', value: nombre(types.length - utilises), tone: 'neutral' },
                ]}
            />

            <div className="overflow-hidden rounded-brand border bg-white">
                <div className="flex flex-col gap-3 border-b p-4 sm:flex-row sm:items-center">
                    <ChampRecherche value={recherche} onChange={setRecherche} placeholder="Rechercher un type d’équipement" />
                    <span className="text-sm text-muted sm:ml-auto">{nombre(lignes.length)} résultat(s)</span>
                    {urlAjout && !ajout && (
                        <Button size="sm" className="h-10" onClick={() => setEdition('nouveau')}>
                            <Plus {...ICON} aria-hidden /> Ajouter un type d’équipement
                        </Button>
                    )}
                </div>
                <SimpleTable
                    columns={colonnes}
                    rows={lignes}
                    rowKey={(t) => t.id}
                    emptyMessage={
                        <span className="flex flex-col items-center gap-2">
                            <span className="text-gray-400" aria-hidden>
                                <Tag {...ICON} />
                            </span>
                            {recherche.trim() ? 'Aucun type pour cette recherche.' : 'Aucun type d’équipement enregistré.'}
                        </span>
                    }
                />
            </div>

            <Dialog open={edition !== null} onOpenChange={(ouvert) => !ouvert && fermer()}>
                <DialogContent className="max-w-xl">
                    {edition !== null && (
                        <Formulaire
                            key={edition === 'nouveau' ? 'nouveau' : edition.id}
                            type={edition === 'nouveau' ? null : edition}
                            url={edition === 'nouveau' ? urlAjout : edition.urls.update}
                            onClose={fermer}
                        />
                    )}
                </DialogContent>
            </Dialog>

            <ConfirmDialog
                open={suppression !== null}
                onOpenChange={(ouvert) => !ouvert && !suppressionEnCours && setSuppression(null)}
                title={`Supprimer « ${suppression?.name ?? ''} » ?`}
                description={
                    suppression && suppression.equipements > 0
                        ? `Ce type est utilisé par ${nombre(suppression.equipements)} équipement(s) du catalogue. Choisissez-leur un autre type avant de le supprimer.`
                        : 'Cette suppression est définitive.'
                }
                confirmLabel="Supprimer"
                confirmIcon={<Trash2 className="size-4" aria-hidden />}
                danger
                processing={suppressionEnCours}
                confirmDisabled={(suppression?.equipements ?? 0) > 0}
                onConfirm={() => void supprimer()}
            />
        </div>
    );
}

const ETAPES = ['Informations', 'Vérification'];
const CHAMPS: Path<Valeurs>[][] = [['name', 'description'], []];

/** Ajout / modification d'un type en 2 étapes (saisie puis vérification). */
function Formulaire({ type, url, onClose }: { type: TypeEquipementLigne | null; url: string | null; onClose: () => void }) {
    const [erreur, setErreur] = useState<string | null>(null);
    const {
        register,
        trigger,
        watch,
        setError,
        handleSubmit,
        formState: { errors, isSubmitting },
    } = useForm<Valeurs>({
        resolver: zodResolver(typeSchema),
        mode: 'onTouched',
        defaultValues: { name: type?.name ?? '', description: type?.description ?? '' },
    });
    const { etape, atteinte, aller, allerA, toutValider, derniere } = useAssistant<Valeurs>(CHAMPS, trigger, type !== null);
    const v = watch();

    const enregistrer = (valeurs: Valeurs) =>
        envoyer<Valeurs>(
            url!,
            { name: valeurs.name.trim(), description: valeurs.description.trim() || null },
            {
                method: type ? 'put' : 'post',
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
                <DialogTitle>{type ? `Modifier « ${type.name} »` : 'Ajouter un type d’équipement'}</DialogTitle>
                <DialogDescription>{`Étape ${etape + 1} sur ${ETAPES.length}`}</DialogDescription>
            </DialogHeader>
            <Stepper steps={ETAPES} current={etape} reached={atteinte} onStepClick={(index) => void allerA(index)} />
            <DialogBody className="space-y-4">
                <ErreurGenerale message={erreur} />
                {etape === 0 ? (
                    <>
                        <Field id="te-name" label="Nom du type" required error={errors.name?.message}>
                            <Input id="te-name" maxLength={255} placeholder="Ex. : Literie" invalid={!!errors.name} autoFocus {...register('name')} />
                        </Field>
                        <Field id="te-description" label="Description" error={errors.description?.message} hint="Facultative : matériel concerné, usage…">
                            <Textarea id="te-description" rows={3} maxLength={2000} placeholder="Ex. : Matelas, oreillers, draps" invalid={!!errors.description} {...register('description')} />
                        </Field>
                    </>
                ) : (
                    <Recap
                        lignes={[
                            { label: 'Nom', valeur: v.name.trim() ? <span className="font-medium">{v.name.trim()}</span> : <span className="text-muted">—</span> },
                            { label: 'Description', valeur: v.description.trim() || <span className="text-muted">—</span> },
                        ]}
                    />
                )}
            </DialogBody>
            <PiedAssistant
                etape={etape}
                derniere={derniere}
                envoi={isSubmitting}
                desactive={!url || v.name.trim() === ''}
                onAnnuler={onClose}
                onPrecedent={() => aller(etape - 1)}
                libelle={type ? 'Enregistrer les modifications' : 'Ajouter'}
            />
        </form>
    );
}
