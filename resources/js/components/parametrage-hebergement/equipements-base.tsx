import { zodResolver } from '@hookform/resolvers/zod';
import { Layers, Pencil, Plus, Sofa, Trash2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Controller, useForm, type Path } from 'react-hook-form';
import type { DataTableColumn } from '@/components/data-table/data-table';
import { RowAction, RowActions } from '@/components/data-table/row-action';
import { SimpleTable } from '@/components/data-table/simple-table';
import { PaginationLocale, usePaginationLocale } from '@/components/departs/shared';
import { ConfirmDialog } from '@/components/feedback/confirm-dialog';
import { ICON } from '@/components/layout/app-sidebar';
import { repartirErreurs } from '@/components/vie-residentielle/shared';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { KpiFilters } from '@/components/ui/kpi-filters';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Stepper } from '@/components/ui/stepper';
import { envoyer } from '@/lib/inertia-form';
import { dateFr, nombre } from '@/lib/text';
import { cn } from '@/lib/utils';
import { categorieEquipementSchema, equipementBaseSchema, type CategorieEquipementValeurs, type EquipementBaseValeurs } from '@/schemas/parametrage-hebergement';
import { ChampRecherche, ErreurGenerale, PiedAssistant, Recap, useAssistant } from './shared';

/** Équipement de base (`TypeChambreController::equipementsBase`). */
export type EquipementBase = {
    id: string;
    libelle: string;
    /** Catégorie facultative (null : sans catégorie). */
    categorie_id: string | null;
    categorie: string | null;
    /** Types de chambre qui l'ont coché. */
    types: number;
    updated_at: string | null;
    urls: { update: string | null; destroy: string | null };
};

/** Catégorie d'équipements de base (`TypeChambreController::categoriesEquipementBase`). */
export type CategorieEquipement = {
    id: string;
    libelle: string;
    /** Équipements de base rangés dans la catégorie. */
    equipements: number;
    urls: { update: string | null; destroy: string | null };
};

/** Filtre du tableau : toutes les catégories, sans catégorie, ou l'identifiant d'une catégorie. */
const TOUTES = '__toutes__';
const SANS = '__sans__';

const sansAccents = (texte: string) =>
    texte
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase();

const typesTexte = (n: number) => (n > 1 ? `${nombre(n)} types de chambre` : `${nombre(n)} type de chambre`);
const equipementsTexte = (n: number) => (n > 1 ? `${nombre(n)} équipements` : `${nombre(n)} équipement`);

type Props = {
    equipements: EquipementBase[];
    categories: CategorieEquipement[];
    urlAjout: string | null;
    /** Ajout d'une catégorie (null : catégories pas encore en place ou sans droit). */
    urlAjoutCategorie: string | null;
    /** Fenêtre d'ajout ouverte depuis le bouton de l'en-tête de la page. */
    ajout: boolean;
    onAjoutFerme: () => void;
};

/**
 * Onglet « Équipements de base » : équipements proposés dans le formulaire « Ajouter un type de chambre » et leurs
 * catégories (facultatives) ; les cases du formulaire sont regroupées par catégorie.
 */
export function EquipementsBase({ equipements, categories, urlAjout, urlAjoutCategorie, ajout, onAjoutFerme }: Props) {
    const [recherche, setRecherche] = useState('');
    const [filtre, setFiltre] = useState(TOUTES);
    const [edition, setEdition] = useState<EquipementBase | null>(null);
    const [suppression, setSuppression] = useState<EquipementBase | null>(null);
    const [suppressionEnCours, setSuppressionEnCours] = useState(false);
    const [categorieEditee, setCategorieEditee] = useState<CategorieEquipement | 'nouvelle' | null>(null);
    const [categorieSupprimee, setCategorieSupprimee] = useState<CategorieEquipement | null>(null);
    const avecCategories = urlAjoutCategorie !== null || categories.length > 0;

    const lignes = useMemo(() => {
        const q = sansAccents(recherche.trim());
        return equipements.filter(
            (e) => (filtre === TOUTES || (filtre === SANS ? e.categorie_id === null : e.categorie_id === filtre)) && (!q || sansAccents(`${e.libelle} ${e.categorie ?? ''}`).includes(q)),
        );
    }, [equipements, recherche, filtre]);
    const pages = usePaginationLocale(lignes);
    const utilises = equipements.filter((e) => e.types > 0).length;
    const sansCategorie = equipements.filter((e) => e.categorie_id === null).length;

    const fermerFormulaire = () => {
        setEdition(null);
        onAjoutFerme();
    };
    const formulaire: EquipementBase | 'nouveau' | null = ajout ? 'nouveau' : edition;

    const supprimer = async (url: string | null, fermer: () => void) => {
        if (!url) return;
        setSuppressionEnCours(true);
        const ok = await envoyer(url, {}, { method: 'delete' });
        setSuppressionEnCours(false);
        if (ok) {
            fermer();
            // Catégorie filtrée supprimée : retour à toutes les catégories.
            if (categorieSupprimee && filtre === categorieSupprimee.id) setFiltre(TOUTES);
        }
    };

    const colonnes: DataTableColumn<EquipementBase>[] = [
        { key: 'libelle', header: 'Équipement', cell: (e) => <span className="font-medium text-gray-900">{e.libelle}</span> },
        ...(avecCategories
            ? [
                  {
                      key: 'categorie',
                      header: 'Catégorie',
                      className: 'whitespace-nowrap',
                      cell: (e: EquipementBase) => (e.categorie ? <Badge variant="neutral">{e.categorie}</Badge> : <span className="text-muted">Sans catégorie</span>),
                  },
              ]
            : []),
        {
            key: 'types',
            header: 'Types de chambre',
            className: 'whitespace-nowrap text-sm',
            cell: (e) => (e.types > 0 ? <span className="text-gray-900">{nombre(e.types)}</span> : <span className="text-muted">Aucun</span>),
        },
        {
            key: 'updated_at',
            header: 'Modifié le',
            className: 'whitespace-nowrap text-sm text-muted',
            cell: (e) => (e.updated_at ? dateFr(e.updated_at) : '—'),
        },
        {
            key: 'actions',
            header: <span className="sr-only">Actions</span>,
            className: 'text-right',
            cell: (e) => (
                <RowActions>
                    {e.urls.update && <RowAction label="Modifier" icon={Pencil} tone="edit" onClick={() => setEdition(e)} />}
                    {e.urls.destroy && <RowAction label="Supprimer" icon={Trash2} tone="danger" onClick={() => setSuppression(e)} />}
                </RowActions>
            ),
        },
    ];

    const tableau = (
        <div className="min-w-0 overflow-hidden rounded-brand border bg-white">
            <div className="flex flex-col gap-3 border-b p-4 sm:flex-row sm:items-center">
                <ChampRecherche value={recherche} onChange={setRecherche} placeholder="Rechercher un équipement" />
                <span className="text-sm text-muted sm:ml-auto">{nombre(lignes.length)} résultat(s)</span>
            </div>
            {/* Clé sur la catégorie : le tableau est recréé à chaque changement de filtre, toutes ses lignes apparaissent en fondu. */}
            <div key={filtre} className="lignes-en-fondu">
                <SimpleTable
                    columns={colonnes}
                    rows={pages.visibles}
                    rowKey={(e) => e.id}
                    emptyMessage={
                        <span className="flex flex-col items-center gap-2">
                            <span className="text-gray-400" aria-hidden>
                                <Sofa {...ICON} />
                            </span>
                            {recherche.trim() || filtre !== TOUTES ? 'Aucun équipement pour cette recherche.' : 'Aucun équipement de base enregistré.'}
                        </span>
                    }
                />
            </div>
            <PaginationLocale {...pages} />
        </div>
    );

    return (
        <div className="space-y-4">
            <KpiFilters
                label="Indicateurs : équipements de base"
                className="xl:grid-cols-3"
                items={[
                    { key: 'total', label: 'Équipements de base', value: nombre(equipements.length), tone: 'green' },
                    { key: 'categories', label: 'Catégories', value: nombre(categories.length), tone: 'amber' },
                    { key: 'utilises', label: 'Cochés dans un type de chambre', value: nombre(utilises), tone: 'blue' },
                ]}
            />

            {avecCategories ? (
                <div className="grid gap-4 lg:grid-cols-[280px_minmax(0,1fr)]">
                    {/* Catégories : servent aussi de filtre du tableau. */}
                    <section aria-labelledby="eb-categories" className="h-fit overflow-hidden rounded-brand border bg-white">
                        <div className="flex items-center gap-2 border-b px-4 py-3">
                            <Layers {...ICON} className="text-primary" aria-hidden />
                            <h2 id="eb-categories" className="text-sm font-medium text-gray-900">
                                Catégories
                            </h2>
                            {urlAjoutCategorie && (
                                <Button variant="secondary" size="sm" className="ml-auto h-8 px-2.5" onClick={() => setCategorieEditee('nouvelle')}>
                                    <Plus className="size-4" aria-hidden /> Ajouter
                                </Button>
                            )}
                        </div>
                        <ul className="divide-y text-sm">
                            {[
                                { id: TOUTES, libelle: 'Toutes les catégories', total: equipements.length, categorie: null },
                                ...categories.map((c) => ({ id: c.id, libelle: c.libelle, total: c.equipements, categorie: c })),
                                ...(sansCategorie > 0 ? [{ id: SANS, libelle: 'Sans catégorie', total: sansCategorie, categorie: null }] : []),
                            ].map((item) => (
                                <li key={item.id} className={cn('flex items-center gap-1 pr-2 transition-colors duration-200', filtre === item.id && 'bg-soft')}>
                                    <button
                                        type="button"
                                        aria-pressed={filtre === item.id}
                                        onClick={() => setFiltre(item.id)}
                                        className={cn(
                                            'flex min-w-0 flex-1 cursor-pointer items-center justify-between gap-2 px-4 py-2.5 text-left transition-colors duration-200',
                                            filtre === item.id ? 'font-medium text-primary' : 'text-gray-800 hover:text-primary',
                                        )}
                                    >
                                        <span className="truncate">{item.libelle}</span>
                                        <span className="shrink-0 text-xs text-muted tabular-nums">{nombre(item.total)}</span>
                                    </button>
                                    {item.categorie?.urls.update && <RowAction label={`Renommer ${item.libelle}`} icon={Pencil} tone="edit" onClick={() => setCategorieEditee(item.categorie)} />}
                                    {item.categorie?.urls.destroy && (
                                        <RowAction label={`Supprimer ${item.libelle}`} icon={Trash2} tone="danger" onClick={() => setCategorieSupprimee(item.categorie)} />
                                    )}
                                </li>
                            ))}
                        </ul>
                        {categories.length === 0 && <p className="border-t px-4 py-3 text-xs text-muted">Aucune catégorie enregistrée : les équipements sont proposés sans regroupement.</p>}
                    </section>
                    {tableau}
                </div>
            ) : (
                tableau
            )}

            <Dialog open={formulaire !== null} onOpenChange={(ouvert) => !ouvert && fermerFormulaire()}>
                <DialogContent className="max-w-xl">
                    {formulaire !== null && (
                        <FormulaireEquipement
                            key={formulaire === 'nouveau' ? 'nouveau' : formulaire.id}
                            equipement={formulaire === 'nouveau' ? null : formulaire}
                            url={formulaire === 'nouveau' ? urlAjout : formulaire.urls.update}
                            categories={avecCategories ? categories : null}
                            categorieParDefaut={filtre === TOUTES || filtre === SANS ? '' : filtre}
                            onClose={fermerFormulaire}
                        />
                    )}
                </DialogContent>
            </Dialog>

            <Dialog open={categorieEditee !== null} onOpenChange={(ouvert) => !ouvert && setCategorieEditee(null)}>
                <DialogContent className="max-w-xl">
                    {categorieEditee !== null && (
                        <FormulaireCategorie
                            key={categorieEditee === 'nouvelle' ? 'nouvelle' : categorieEditee.id}
                            categorie={categorieEditee === 'nouvelle' ? null : categorieEditee}
                            url={categorieEditee === 'nouvelle' ? urlAjoutCategorie : categorieEditee.urls.update}
                            onClose={() => setCategorieEditee(null)}
                        />
                    )}
                </DialogContent>
            </Dialog>

            <ConfirmDialog
                open={suppression !== null}
                onOpenChange={(ouvert) => !ouvert && !suppressionEnCours && setSuppression(null)}
                title={`Supprimer « ${suppression?.libelle ?? ''} » ?`}
                description={
                    suppression && suppression.types > 0
                        ? `L’équipement ne sera plus proposé à la création d’un type de chambre. Les ${typesTexte(suppression.types)} qui l’ont coché le conservent.`
                        : 'L’équipement ne sera plus proposé à la création d’un type de chambre.'
                }
                confirmLabel="Supprimer"
                confirmIcon={<Trash2 className="size-4" aria-hidden />}
                danger
                processing={suppressionEnCours}
                onConfirm={() => void supprimer(suppression?.urls.destroy ?? null, () => setSuppression(null))}
            />

            <ConfirmDialog
                open={categorieSupprimee !== null}
                onOpenChange={(ouvert) => !ouvert && !suppressionEnCours && setCategorieSupprimee(null)}
                title={`Supprimer la catégorie « ${categorieSupprimee?.libelle ?? ''} » ?`}
                description={
                    categorieSupprimee && categorieSupprimee.equipements > 0
                        ? `Ses ${equipementsTexte(categorieSupprimee.equipements)} restent proposés, sans catégorie.`
                        : 'Cette catégorie ne contient aucun équipement.'
                }
                confirmLabel="Supprimer"
                confirmIcon={<Trash2 className="size-4" aria-hidden />}
                danger
                processing={suppressionEnCours}
                onConfirm={() => void supprimer(categorieSupprimee?.urls.destroy ?? null, () => setCategorieSupprimee(null))}
            />
        </div>
    );
}

const ETAPES = ['Informations', 'Vérification'];
const CHAMPS_EQUIPEMENT: Path<EquipementBaseValeurs>[][] = [['categorie_id', 'libelle'], []];
const SANS_CATEGORIE = '__aucune__';

/** Ajout / modification d'un équipement de base en 2 étapes : catégorie (facultative) et libellé, puis vérification. */
function FormulaireEquipement({
    equipement,
    url,
    categories,
    categorieParDefaut,
    onClose,
}: {
    equipement: EquipementBase | null;
    url: string | null;
    /** Catégories enregistrées (null : catégories pas encore en place, champ masqué). */
    categories: CategorieEquipement[] | null;
    categorieParDefaut: string;
    onClose: () => void;
}) {
    const [erreur, setErreur] = useState<string | null>(null);
    const {
        register,
        control,
        trigger,
        watch,
        setError,
        handleSubmit,
        formState: { errors, isSubmitting },
    } = useForm<EquipementBaseValeurs>({
        resolver: zodResolver(equipementBaseSchema),
        mode: 'onTouched',
        defaultValues: { libelle: equipement?.libelle ?? '', categorie_id: equipement ? (equipement.categorie_id ?? '') : categorieParDefaut },
    });
    const { etape, atteinte, aller, allerA, toutValider, derniere } = useAssistant<EquipementBaseValeurs>(CHAMPS_EQUIPEMENT, trigger, equipement !== null);
    const v = watch();
    const libelle = v.libelle.trim();
    const renomme = equipement !== null && libelle !== '' && libelle !== equipement.libelle && equipement.types > 0;
    const nomCategorie = categories?.find((c) => c.id === v.categorie_id)?.libelle;

    const enregistrer = (valeurs: EquipementBaseValeurs) =>
        envoyer<EquipementBaseValeurs>(
            url!,
            { libelle: valeurs.libelle.trim(), ...(categories ? { categorie_id: valeurs.categorie_id || null } : {}) },
            {
                method: equipement ? 'put' : 'post',
                onSuccess: onClose,
                onError: (erreurs) => setErreur(repartirErreurs(erreurs, CHAMPS_EQUIPEMENT, (champ, e) => setError(champ, e), aller)),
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
                <DialogTitle>{equipement ? `Modifier « ${equipement.libelle} »` : 'Ajouter un équipement de base'}</DialogTitle>
                <DialogDescription>{`Étape ${etape + 1} sur ${ETAPES.length}`}</DialogDescription>
            </DialogHeader>
            <Stepper steps={ETAPES} current={etape} reached={atteinte} onStepClick={(index) => void allerA(index)} />
            <DialogBody className="space-y-4">
                <ErreurGenerale message={erreur} />
                {etape === 0 ? (
                    <>
                        <p className="text-xs text-muted">
                            Les champs marqués <span className="text-red-600">*</span> sont obligatoires.
                        </p>
                        {categories && (
                            <Field
                                id="eb-categorie"
                                label="Catégorie"
                                error={errors.categorie_id?.message}
                                hint={
                                    categories.length === 0
                                        ? 'Facultative. Aucune catégorie enregistrée : ajoutez-en depuis le panneau « Catégories ».'
                                        : 'Facultative.'
                                }
                            >
                                <Controller
                                    control={control}
                                    name="categorie_id"
                                    render={({ field }) => (
                                        <Select value={field.value || SANS_CATEGORIE} onValueChange={(valeur) => field.onChange(valeur === SANS_CATEGORIE ? '' : valeur)}>
                                            <SelectTrigger id="eb-categorie" autoFocus className="h-10" invalid={!!errors.categorie_id}>
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value={SANS_CATEGORIE}>Sans catégorie</SelectItem>
                                                {categories.map((c) => (
                                                    <SelectItem key={c.id} value={c.id}>
                                                        {c.libelle}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    )}
                                />
                            </Field>
                        )}
                        <Field id="eb-libelle" label="Libellé de l’équipement" required error={errors.libelle?.message}>
                            <Input id="eb-libelle" maxLength={100} placeholder="Ex. : Lit superposé" invalid={!!errors.libelle} autoFocus={!categories} {...register('libelle')} />
                        </Field>
                    </>
                ) : (
                    <Recap
                        lignes={[
                            ...(categories ? [{ label: 'Catégorie', valeur: nomCategorie ?? <span className="text-muted">Sans catégorie</span> }] : []),
                            { label: 'Libellé', valeur: libelle ? <span className="font-medium">{libelle}</span> : <span className="text-muted">—</span> },
                            ...(renomme ? [{ label: 'Types de chambre mis à jour', valeur: typesTexte(equipement.types) }] : []),
                        ]}
                    />
                )}
            </DialogBody>
            <PiedAssistant
                etape={etape}
                derniere={derniere}
                envoi={isSubmitting}
                desactive={!url || libelle === ''}
                onAnnuler={onClose}
                onPrecedent={() => aller(etape - 1)}
                libelle={equipement ? 'Enregistrer les modifications' : 'Ajouter'}
            />
        </form>
    );
}

const CHAMPS_CATEGORIE: Path<CategorieEquipementValeurs>[][] = [['libelle']];

/** Ajout / renommage d'une catégorie : un seul écran (nom). */
function FormulaireCategorie({ categorie, url, onClose }: { categorie: CategorieEquipement | null; url: string | null; onClose: () => void }) {
    const [erreur, setErreur] = useState<string | null>(null);
    const {
        register,
        watch,
        setError,
        handleSubmit,
        formState: { errors, isSubmitting },
    } = useForm<CategorieEquipementValeurs>({
        resolver: zodResolver(categorieEquipementSchema),
        mode: 'onTouched',
        defaultValues: { libelle: categorie?.libelle ?? '' },
    });
    const libelle = watch('libelle').trim();

    const enregistrer = (valeurs: CategorieEquipementValeurs) =>
        envoyer<CategorieEquipementValeurs>(
            url!,
            { libelle: valeurs.libelle.trim() },
            {
                method: categorie ? 'put' : 'post',
                onSuccess: onClose,
                onError: (erreurs) => setErreur(repartirErreurs(erreurs, CHAMPS_CATEGORIE, (champ, e) => setError(champ, e), () => undefined)),
            },
        );

    return (
        <form
            noValidate
            className="flex min-h-0 flex-col"
            onSubmit={(event) => {
                setErreur(null);
                void handleSubmit(enregistrer)(event);
            }}
        >
            <DialogHeader>
                <DialogTitle>{categorie ? `Renommer « ${categorie.libelle} »` : 'Ajouter une catégorie'}</DialogTitle>
                <DialogDescription>
                    {categorie && categorie.equipements > 0
                        ? `${equipementsTexte(categorie.equipements)} rangé(s) dans cette catégorie.`
                        : 'Les équipements de base peuvent être regroupés par catégorie.'}
                </DialogDescription>
            </DialogHeader>
            <DialogBody className="space-y-4">
                <ErreurGenerale message={erreur} />
                <Field id="cat-libelle" label="Nom de la catégorie" required error={errors.libelle?.message} hint="Ex. : Mobilier, Sanitaires. 100 caractères au maximum.">
                    <Input id="cat-libelle" maxLength={100} placeholder="Ex. : Multimédia" invalid={!!errors.libelle} autoFocus {...register('libelle')} />
                </Field>
            </DialogBody>
            <PiedAssistant
                etape={0}
                derniere
                envoi={isSubmitting}
                desactive={!url || libelle === ''}
                onAnnuler={onClose}
                onPrecedent={() => undefined}
                libelle={categorie ? 'Enregistrer' : 'Ajouter'}
            />
        </form>
    );
}
