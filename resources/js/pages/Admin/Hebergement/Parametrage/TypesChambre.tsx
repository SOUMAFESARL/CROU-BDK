import { zodResolver } from '@hookform/resolvers/zod';
import { BedDouble, Check, Eye, Pencil, Plus, Sofa, Trash2, X } from 'lucide-react';
import { useState } from 'react';
import { Controller, useForm, type Path } from 'react-hook-form';
import { Liste, Section, Texte } from '@/components/absences/details-sheet';
import { DataTable, type DataTableColumn } from '@/components/data-table/data-table';
import { RowAction, RowActions } from '@/components/data-table/row-action';
import { ConfirmDialog } from '@/components/feedback/confirm-dialog';
import { AdminLayout } from '@/components/layout/admin-layout';
import { ICON } from '@/components/layout/app-sidebar';
import { fcfa } from '@/components/paiements/shared';
import { EquipementsBase, type CategorieEquipement, type EquipementBase } from '@/components/parametrage-hebergement/equipements-base';
import { ChampRecherche, ErreurGenerale, PiedAssistant, Recap, useAssistant, useRecherche } from '@/components/parametrage-hebergement/shared';
import { repartirErreurs } from '@/components/vie-residentielle/shared';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { KpiFilters } from '@/components/ui/kpi-filters';
import { PageHeader } from '@/components/ui/page-header';
import { Sheet, SheetClose, SheetContent, SheetDescription, SheetTitle } from '@/components/ui/sheet';
import { Stepper } from '@/components/ui/stepper';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';
import { envoyer } from '@/lib/inertia-form';
import { symboleDevise } from '@/lib/systeme';
import { nombre, saisieMilliers } from '@/lib/text';
import { cn } from '@/lib/utils';
import { enNombre, typeChambreSchema, type TypeChambreValeurs } from '@/schemas/parametrage-hebergement';
import type { Paginated } from '@/types/global';

type TypeChambre = {
    id: string;
    name: string;
    description: string | null;
    superficie: number | null;
    montant: number;
    nb_lits: number;
    equipements: string[];
    chambres: number;
    urls: { update: string | null; destroy: string | null };
};

type Props = {
    types: Paginated<TypeChambre>;
    stats: { total: number; chambres: number; loyer_min: number | null; loyer_max: number | null };
    /** Équipements de base proposés dans le formulaire (onglet « Équipements de base »). */
    equipementsDisponibles: string[];
    /** Catégorie de chaque équipement proposé (libellé => catégorie) : regroupe les cases du formulaire. */
    categoriesEquipements: Record<string, string | null>;
    equipementsBase: EquipementBase[];
    /** Catégories des équipements de base (facultatives). */
    categoriesEquipementBase: CategorieEquipement[];
    onglet: 'types' | 'equipements';
    filters: { q: string };
    urls: { index: string; store: string | null; equipement_store: string | null; categorie_store: string | null };
};

/**
 * Types de chambre (remplace `parametrage-herb/type-chambre/index.blade.php`) ; actions `store`, `update`, `destroy` inchangées.
 * Onglet « Équipements de base » : équipements proposés dans le formulaire d'un type de chambre.
 */
export default function TypesChambre({ types, stats, equipementsDisponibles, categoriesEquipements, equipementsBase, categoriesEquipementBase, onglet: ongletInitial, filters, urls }: Props) {
    const [onglet, setOnglet] = useState<string>(ongletInitial);
    const [ajoutEquipement, setAjoutEquipement] = useState(false);
    // L'onglet est conservé dans l'adresse (retour sur le même onglet après un rechargement).
    const changerOnglet = (valeur: string) => {
        setOnglet(valeur);
        const adresse = new URL(window.location.href);
        if (valeur === 'equipements') adresse.searchParams.set('onglet', 'equipements');
        else adresse.searchParams.delete('onglet');
        window.history.replaceState(window.history.state, '', adresse.toString());
    };
    const [recherche, setRecherche] = useRecherche(urls.index, filters.q, {}, ['types', 'stats', 'filters']);
    const [detail, setDetail] = useState<TypeChambre | null>(null);
    const [edition, setEdition] = useState<TypeChambre | 'nouveau' | null>(null);
    const [suppression, setSuppression] = useState<TypeChambre | null>(null);
    const [suppressionEnCours, setSuppressionEnCours] = useState(false);

    const supprimer = async () => {
        if (!suppression?.urls.destroy) return;
        setSuppressionEnCours(true);
        const ok = await envoyer(suppression.urls.destroy, {}, { method: 'delete' });
        setSuppressionEnCours(false);
        if (ok) setSuppression(null);
    };

    const colonnes: DataTableColumn<TypeChambre>[] = [
        {
            key: 'type',
            header: 'Type',
            cell: (t) => (
                <div className="min-w-40">
                    <p className="font-medium text-gray-900">{t.name}</p>
                    {t.description && <p className="line-clamp-1 text-xs text-muted">{t.description}</p>}
                </div>
            ),
        },
        { key: 'montant', header: 'Loyer mensuel', className: 'whitespace-nowrap tabular-nums', cell: (t) => fcfa(t.montant) },
        { key: 'nb_lits', header: 'Lits par chambre', className: 'whitespace-nowrap tabular-nums', cell: (t) => nombre(t.nb_lits) },
        { key: 'superficie', header: 'Superficie', className: 'whitespace-nowrap', cell: (t) => (t.superficie ? `${nombre(t.superficie)} m²` : <span className="text-gray-400">—</span>) },
        {
            key: 'equipements',
            header: 'Équipements',
            cell: (t) =>
                t.equipements.length === 0 ? (
                    <span className="text-muted">Aucun</span>
                ) : (
                    <div className="flex max-w-64 flex-wrap gap-1" title={t.equipements.join(', ')}>
                        {t.equipements.slice(0, 3).map((e) => (
                            <Badge key={e} variant="success">
                                {e}
                            </Badge>
                        ))}
                        {t.equipements.length > 3 && <Badge variant="neutral">+{t.equipements.length - 3}</Badge>}
                    </div>
                ),
        },
        { key: 'chambres', header: 'Chambres', className: 'tabular-nums', cell: (t) => nombre(t.chambres) },
        {
            key: 'actions',
            header: <span className="sr-only">Actions</span>,
            className: 'text-right',
            cell: (t) => (
                <RowActions nom={t.name}>
                    <RowAction label="Voir les détails" icon={Eye} tone="view" onClick={() => setDetail(t)} />
                    {t.urls.update && <RowAction label="Modifier" icon={Pencil} tone="edit" onClick={() => setEdition(t)} />}
                    {t.urls.destroy && <RowAction label="Supprimer" icon={Trash2} tone="danger" onClick={() => setSuppression(t)} />}
                </RowActions>
            ),
        },
    ];

    return (
        <AdminLayout title="Types de chambre">
            <PageHeader
                title="Types de chambre"
                aside={
                    onglet === 'types'
                        ? urls.store && (
                              <Button size="sm" className="h-10" onClick={() => setEdition('nouveau')}>
                                  <Plus className="size-4" aria-hidden /> Ajouter un type de chambre
                              </Button>
                          )
                        : urls.equipement_store && (
                              <Button size="sm" className="h-10" onClick={() => setAjoutEquipement(true)}>
                                  <Plus className="size-4" aria-hidden /> Ajouter un équipement de base
                              </Button>
                          )
                }
            />

            <Tabs value={onglet} onValueChange={changerOnglet}>
                <TabsList aria-label="Types de chambre">
                    <TabsTrigger value="types">
                        <BedDouble {...ICON} aria-hidden /> Types de chambre
                    </TabsTrigger>
                    <TabsTrigger value="equipements">
                        <Sofa {...ICON} aria-hidden /> Équipements de base
                    </TabsTrigger>
                </TabsList>

                <TabsContent value="types">
                    <KpiFilters
                        label="Indicateurs des types de chambre"
                        className="mb-4 xl:grid-cols-3"
                        items={[
                            { key: 'total', label: 'Types de chambre', value: nombre(stats.total), tone: 'green' },
                            { key: 'chambres', label: 'Chambres rattachées', value: nombre(stats.chambres), tone: 'blue' },
                            {
                                key: 'loyers',
                                label: 'Loyers mensuels',
                                value: stats.loyer_min === null ? '—' : stats.loyer_min === stats.loyer_max ? fcfa(stats.loyer_min) : `${nombre(stats.loyer_min)} à ${fcfa(stats.loyer_max ?? 0)}`,
                                tone: 'amber',
                            },
                        ]}
                    />

                    <DataTable
                        columns={colonnes}
                        data={types}
                        rowKey={(t) => t.id}
                        onRowClick={setDetail}
                        toolbar={
                            <>
                                <ChampRecherche value={recherche} onChange={setRecherche} placeholder="Rechercher un type de chambre" />
                                <span className="text-sm text-muted sm:ml-auto">{nombre(types.total)} résultat(s)</span>
                            </>
                        }
                        emptyMessage={
                            <span className="flex flex-col items-center gap-2">
                                <BedDouble {...ICON} className="text-gray-400" aria-hidden />
                                {filters.q ? 'Aucun résultat pour cette recherche.' : 'Aucun type de chambre enregistré.'}
                            </span>
                        }
                    />
                </TabsContent>

                <TabsContent value="equipements">
                    <EquipementsBase
                        equipements={equipementsBase}
                        categories={categoriesEquipementBase}
                        urlAjout={urls.equipement_store}
                        urlAjoutCategorie={urls.categorie_store}
                        ajout={ajoutEquipement}
                        onAjoutFerme={() => setAjoutEquipement(false)}
                    />
                </TabsContent>
            </Tabs>

            <Sheet open={detail !== null} onOpenChange={(ouvert) => !ouvert && setDetail(null)}>
                <SheetContent side="right" showCloseButton={false} className="w-full gap-0 p-0 sm:max-w-md">
                    {detail && <Details type={detail} disponibles={equipementsDisponibles} categories={categoriesEquipements} />}
                </SheetContent>
            </Sheet>

            <Dialog open={edition !== null} onOpenChange={(ouvert) => !ouvert && setEdition(null)}>
                <DialogContent className="max-w-2xl">
                    {edition !== null && (
                        <Formulaire
                            key={edition === 'nouveau' ? 'nouveau' : edition.id}
                            type={edition === 'nouveau' ? null : edition}
                            url={edition === 'nouveau' ? urls.store : edition.urls.update}
                            disponibles={equipementsDisponibles}
                            categories={categoriesEquipements}
                            onClose={() => setEdition(null)}
                        />
                    )}
                </DialogContent>
            </Dialog>

            <ConfirmDialog
                open={suppression !== null}
                onOpenChange={(ouvert) => !ouvert && setSuppression(null)}
                title={`Supprimer le type « ${suppression?.name ?? ''} » ?`}
                description={
                    suppression && suppression.chambres > 0
                        ? `${nombre(suppression.chambres)} chambre(s) utilisent ce type (loyer, capacité). Changez leur type avant de le supprimer.`
                        : 'Cette suppression est définitive.'
                }
                confirmLabel="Supprimer"
                confirmIcon={<Trash2 className="size-4" aria-hidden />}
                danger
                processing={suppressionEnCours}
                confirmDisabled={(suppression?.chambres ?? 0) > 0}
                onConfirm={() => void supprimer()}
            />
        </AdminLayout>
    );
}

const ETAPES = ['Identification', 'Loyer', 'Équipements', 'Vérification'];
const CHAMPS: Path<TypeChambreValeurs>[][] = [['name', 'nb_lits', 'description', 'superficie'], ['montant'], ['equipements'], []];

/** Équipements regroupés par catégorie (cases du formulaire, volet de détail). */
function groupesEquipements(liste: string[], categories: Record<string, string | null>): { categorie: string; equipements: string[] }[] {
    // Catégories pas encore paramétrées (migration non passée) : un seul groupe.
    if (Object.keys(categories).length === 0) return [{ categorie: 'Équipements', equipements: liste }];
    const groupes = new Map<string, string[]>();
    liste.forEach((equipement) => {
        const categorie = categories[equipement] || 'Sans catégorie';
        groupes.set(categorie, [...(groupes.get(categorie) ?? []), equipement]);
    });
    return [...groupes.entries()].map(([categorie, equipements]) => ({ categorie, equipements }));
}

/** Volet de détail d'un type de chambre (bouton « Voir les détails » ou clic sur la ligne) : description et équipements complets. */
function Details({ type, disponibles, categories }: { type: TypeChambre; disponibles: string[]; categories: Record<string, string | null> }) {
    // Ordre de la liste proposée (par catégorie) ; les anciens équipements hors liste viennent en dernier.
    const equipements = [...disponibles.filter((e) => type.equipements.includes(e)), ...type.equipements.filter((e) => !disponibles.includes(e))];

    return (
        <>
            <header className="flex items-start gap-3 border-b px-5 py-4">
                <span className="flex size-11 shrink-0 items-center justify-center rounded-brand bg-soft text-primary" aria-hidden>
                    <BedDouble {...ICON} />
                </span>
                <div className="min-w-0 flex-1">
                    <SheetDescription className="text-xs text-muted">Type de chambre</SheetDescription>
                    <SheetTitle className="text-lg font-medium break-words text-gray-900">{type.name}</SheetTitle>
                </div>
                <SheetClose className="inline-flex size-8 cursor-pointer items-center justify-center rounded-brand text-muted transition-colors hover:bg-soft hover:text-primary focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none">
                    <X {...ICON} aria-hidden />
                    <span className="sr-only">Fermer</span>
                </SheetClose>
            </header>

            <div className="min-h-0 flex-1 space-y-6 overflow-y-auto px-5 py-5">
                <Section titre="Caractéristiques">
                    <Liste
                        lignes={[
                            ['Loyer mensuel', fcfa(type.montant)],
                            ['Lits par chambre', nombre(type.nb_lits)],
                            ['Superficie', type.superficie ? `${nombre(type.superficie)} m²` : 'Non renseignée'],
                            ['Chambres rattachées', nombre(type.chambres)],
                        ]}
                    />
                </Section>
                <Section titre="Description">
                    {type.description ? <Texte>{type.description}</Texte> : <p className="text-sm text-muted">Aucune description.</p>}
                </Section>
                <Section titre={`Équipements (${equipements.length})`}>
                    {equipements.length === 0 ? (
                        <p className="text-sm text-muted">Aucun équipement.</p>
                    ) : (
                        <div className="space-y-3">
                            {groupesEquipements(equipements, categories).map((groupe) => (
                                <div key={groupe.categorie} className="space-y-1.5">
                                    <p className="text-xs text-muted">{groupe.categorie}</p>
                                    <div className="flex flex-wrap gap-1.5">
                                        {groupe.equipements.map((e) => (
                                            <Badge key={e} variant="success">
                                                {e}
                                            </Badge>
                                        ))}
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}
                </Section>
            </div>
        </>
    );
}

function Formulaire({
    type,
    url,
    disponibles,
    categories,
    onClose,
}: {
    type: TypeChambre | null;
    url: string | null;
    disponibles: string[];
    categories: Record<string, string | null>;
    onClose: () => void;
}) {
    const [erreur, setErreur] = useState<string | null>(null);
    const {
        register,
        control,
        trigger,
        watch,
        setValue,
        setError,
        handleSubmit,
        formState: { errors, isSubmitting },
    } = useForm<TypeChambreValeurs>({
        resolver: zodResolver(typeChambreSchema),
        mode: 'onTouched',
        defaultValues: {
            name: type?.name ?? '',
            description: type?.description ?? '',
            superficie: type?.superficie ? String(type.superficie) : '',
            nb_lits: type ? String(type.nb_lits) : '',
            montant: type ? String(type.montant) : '',
            // Seuls les équipements de la liste proposée sont repris (les anciens hors liste sont écartés pour l'instant).
            equipements: (type?.equipements ?? []).filter((e) => disponibles.includes(e)),
        },
    });
    // Navigation libre entre les étapes : la saisie n'est vérifiée qu'à l'enregistrement.
    const { etape, atteinte, aller, toutValider, derniere } = useAssistant<TypeChambreValeurs>(CHAMPS, trigger, true);
    const v = watch();
    // Le bouton d'enregistrement reste grisé tant qu'un champ obligatoire est vide.
    const manquants = {
        name: !v.name.trim(),
        nb_lits: !v.nb_lits.trim(),
        montant: !v.montant.trim(),
        equipements: v.equipements.length === 0,
    };
    const incomplet = Object.values(manquants).some(Boolean);
    const aRenseigner = <span className="font-medium text-red-600">À renseigner</span>;
    const liste = disponibles;

    const enregistrer = (valeurs: TypeChambreValeurs) =>
        envoyer<TypeChambreValeurs>(
            url!,
            {
                name: valeurs.name.trim(),
                description: valeurs.description.trim(),
                superficie: enNombre(valeurs.superficie),
                nb_lits: enNombre(valeurs.nb_lits),
                montant: enNombre(valeurs.montant),
                // Même forme que l'ancien formulaire : equipement[Chaise]=Chaise.
                equipement: Object.fromEntries(valeurs.equipements.map((e) => [e, e])),
            },
            {
                method: type ? 'put' : 'post',
                onSuccess: onClose,
                onError: (erreurs) =>
                    setErreur(
                        repartirErreurs(
                            Object.fromEntries(Object.entries(erreurs).map(([cle, message]) => [cle.startsWith('equipement') ? 'equipements' : cle, message])),
                            CHAMPS,
                            (champ, e) => setError(champ, e),
                            aller,
                        ),
                    ),
            },
        );

    return (
        <form
            noValidate
            className="flex min-h-0 flex-col"
            onSubmit={async (event) => {
                event.preventDefault();
                setErreur(null);
                if (!derniere) aller(etape + 1);
                else if (await toutValider()) await handleSubmit(enregistrer)();
            }}
        >
            <DialogHeader>
                <DialogTitle>{type ? `Modifier le type « ${type.name} »` : 'Ajouter un type de chambre'}</DialogTitle>
                <DialogDescription>
                    Étape {etape + 1} sur {ETAPES.length}
                    {type && type.chambres > 0 && ` · ${nombre(type.chambres)} chambre(s) utilisent ce type`}
                </DialogDescription>
            </DialogHeader>
            <Stepper steps={ETAPES} current={etape} reached={atteinte} onStepClick={aller} />
            <DialogBody className="space-y-4">
                <ErreurGenerale message={erreur} />

                {etape === 0 && (
                    <>
                        <Field id="tc-name" label="Nom du type" required error={errors.name?.message}>
                            <Input id="tc-name" maxLength={100} placeholder="Ex. Individuelle, Double…" invalid={!!errors.name} autoFocus {...register('name')} />
                        </Field>
                        <Field
                            id="tc-lits"
                            label="Nombre de lits par chambre"
                            required
                            error={errors.nb_lits?.message}
                            hint={type && type.chambres > 0 ? 'De 1 à 3. Les chambres déjà créées gardent leurs lits jusqu’à leur prochaine modification.' : 'De 1 à 3. Repris par chaque chambre créée avec ce type.'}
                        >
                            <Input id="tc-lits" inputMode="numeric" maxLength={1} placeholder="Ex. 2" invalid={!!errors.nb_lits} {...register('nb_lits')} />
                        </Field>
                        <Field id="tc-description" label="Description" error={errors.description?.message}>
                            <Textarea id="tc-description" rows={3} maxLength={2000} placeholder="Ex. Pour deux personnes, deux lits" invalid={!!errors.description} {...register('description')} />
                        </Field>
                        <Field id="tc-superficie" label="Superficie (m²)" error={errors.superficie?.message} hint="Facultative">
                            <Input id="tc-superficie" inputMode="numeric" placeholder="Ex. 12" invalid={!!errors.superficie} {...register('superficie')} />
                        </Field>
                    </>
                )}

                {etape === 1 && (
                    <Controller
                        control={control}
                        name="montant"
                        render={({ field }) => (
                            <Field id="tc-montant" label={`Loyer mensuel (${symboleDevise()})`} required error={errors.montant?.message}>
                                <Input
                                    id="tc-montant"
                                    inputMode="numeric"
                                    placeholder="Ex. 6 000"
                                    invalid={!!errors.montant}
                                    value={saisieMilliers(field.value)}
                                    onChange={(event) => field.onChange(event.target.value.replace(/\D/g, ''))}
                                    onBlur={field.onBlur}
                                    ref={field.ref}
                                />
                            </Field>
                        )}
                    />
                )}

                {etape === 2 && (
                    <fieldset className="space-y-3">
                        <legend className="flex w-full items-center justify-between gap-3 text-sm font-medium text-gray-800">
                            <span>
                                Équipements de base <span className="text-red-600">*</span>
                            </span>
                            <button
                                type="button"
                                className="cursor-pointer text-sm font-normal text-primary hover:underline"
                                onClick={() => setValue('equipements', v.equipements.length === liste.length ? [] : liste, { shouldValidate: true, shouldDirty: true })}
                            >
                                {v.equipements.length === liste.length ? 'Tout décocher' : 'Tout cocher'}
                            </button>
                        </legend>
                        <Controller
                            control={control}
                            name="equipements"
                            render={({ field }) => (
                                <div className="space-y-4">
                                    {groupesEquipements(liste, categories).map((groupe, rang) => (
                                        <div key={groupe.categorie} role="group" aria-labelledby={`tc-cat-${rang}`} className="space-y-2">
                                            <p id={`tc-cat-${rang}`} className="text-xs font-medium tracking-wide text-muted uppercase">
                                                {groupe.categorie}
                                            </p>
                                            <div className="grid grid-cols-2 gap-2 sm:grid-cols-3">
                                                {groupe.equipements.map((equipement) => {
                                                    const coche = field.value.includes(equipement);
                                                    const id = `tc-eq-${equipement}`;
                                                    return (
                                                        <label
                                                            key={equipement}
                                                            htmlFor={id}
                                                            className={cn(
                                                                'flex cursor-pointer items-center gap-2.5 rounded-brand border px-3 py-2.5 text-sm transition-colors',
                                                                coche ? 'border-primary bg-soft text-gray-900' : 'border-gray-200 bg-white text-muted hover:border-gray-300',
                                                            )}
                                                        >
                                                            <Checkbox
                                                                id={id}
                                                                checked={coche}
                                                                onCheckedChange={(valeur) =>
                                                                    field.onChange(valeur === true ? [...field.value, equipement] : field.value.filter((e) => e !== equipement))
                                                                }
                                                            />
                                                            {equipement}
                                                        </label>
                                                    );
                                                })}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        />
                        {errors.equipements && (
                            <p role="alert" className="text-xs font-medium text-red-600">
                                {errors.equipements.message}
                            </p>
                        )}
                    </fieldset>
                )}

                {etape === 3 && (
                    <Recap
                        lignes={[
                            { label: 'Nom', valeur: manquants.name ? aRenseigner : <span className="font-medium">{v.name.trim()}</span> },
                            { label: 'Lits par chambre', valeur: manquants.nb_lits ? aRenseigner : <span className="font-medium">{v.nb_lits}</span> },
                            { label: 'Description', valeur: v.description.trim() || <span className="text-muted">Aucune</span> },
                            { label: 'Superficie', valeur: v.superficie ? `${nombre(enNombre(v.superficie))} m²` : <span className="text-muted">Non renseignée</span> },
                            { label: 'Loyer mensuel', valeur: manquants.montant ? aRenseigner : <span className="font-medium">{fcfa(enNombre(v.montant) ?? 0)}</span> },
                            {
                                label: `Équipements (${v.equipements.length})`,
                                valeur: manquants.equipements ? (
                                    aRenseigner
                                ) : (
                                    <span className="flex flex-wrap gap-1 sm:justify-end">
                                        {v.equipements.map((e) => (
                                            <Badge key={e} variant="success">
                                                <Check className="size-3" aria-hidden /> {e}
                                            </Badge>
                                        ))}
                                    </span>
                                ),
                            },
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
                libelle={type ? 'Enregistrer les modifications' : 'Ajouter le type'}
            />
        </form>
    );
}
