import { zodResolver } from '@hookform/resolvers/zod';
import { router } from '@inertiajs/react';
import { ArrowLeft, ArrowRight, Ban, Check, Copy, FilePlus2, Hash, Info, Link2, Loader2, PenLine, Search, UserRound, Users } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { useForm, useWatch } from 'react-hook-form';
import { toast } from 'sonner';
import { z } from 'zod';
import { ConfirmDialog } from '@/components/feedback/confirm-dialog';
import { ICON } from '@/components/layout/app-sidebar';
import { ChoixCarte, dateHeure, Encadre, Lignes, repartirErreurs } from '@/components/vie-residentielle/shared';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Stepper } from '@/components/ui/stepper';
import { Textarea } from '@/components/ui/textarea';
import { envoyer } from '@/lib/inertia-form';

/** Niveau du volet (`DemandeParDerogation::etape`). */
type Etape = 'ouverte' | 'provisoire' | 'commission' | 'publiee' | 'indisponible';

type LienEnvoye = {
    id: string;
    /** Matricules ou numéros de table autorisés. */
    identifiants: string[];
    /** Demandes déjà déposées avec ce lien. */
    deposees: number;
    volet: string;
    statut: 'en_attente' | 'utilise' | 'revoque' | 'expire';
    expire_at: string;
    cree_par: string | null;
    created_at: string | null;
    url_revoquer: string | null;
};

/** Contexte du bouton « Demande par dérogation » (`DemandeParDerogation::contexte`), null s'il n'est pas proposé. */
export type ContexteDerogation = {
    campagne: { id: string; libelle: string };
    volets: { value: 'admission' | 'readmission'; label: string; etape: Etape; destination: string | null; obstacle: string | null; avertissement: string | null }[];
    liens: LienEnvoye[];
    /** Actions permises (accès à la route) ; null : bouton ou choix non affiché. `etudiants` : recherche des anciens résidents (réadmission). */
    urls: { preparer: string | null; lien: string | null; etudiants: string | null };
    duree: { defaut: number; min: number; max: number };
    /** Nombre maximal d'étudiants pour un même lien. */
    etudiantsMax: number;
    /** Lien tout juste créé, montré une fois pour être copié. */
    dernierLien: { url: string; identifiants: string[] } | null;
};

type AncienResident = { id: string; nom: string; matricule: string | null };

const ETAPES = ['Demande', 'Détails', 'Confirmation'];

type Valeurs = {
    volet: string;
    mode: 'saisie' | 'lien' | '';
    /** Lien pour un seul étudiant ou pour plusieurs. */
    portee: 'un' | 'plusieurs' | '';
    etudiant: string;
    identifiant: string;
    identifiants: string;
    motif: string;
    duree: string;
};

const CHAMPS_ETAPES: (keyof Valeurs)[][] = [['volet', 'mode', 'portee'], ['etudiant', 'identifiant', 'identifiants', 'motif', 'duree'], []];

/** Matricule ou numéro de table normalisé comme par le serveur (`DemandeParDerogation::normaliser`, `FORMAT_IDENTIFIANT`). */
const normaliser = (numero: string) => numero.replace(/\s+/g, '').toUpperCase();
const FORMAT_NUMERO = /^[A-Z0-9][A-Z0-9\-/.]{1,49}$/;
/** Numéros d'une liste (un par ligne, ou séparés par des espaces, virgules, points-virgules), sans doublon. */
const listeNumeros = (texte: string) => [...new Set(texte.split(/[\s,;]+/).map(normaliser).filter(Boolean))];
const MESSAGE_FORMAT = 'lettres, chiffres, « - », « / » ou « . »';

/** Numéros envoyés au serveur pour un lien. */
const numerosDuLien = (v: Pick<Valeurs, 'portee' | 'identifiant' | 'identifiants'>) => (v.portee === 'un' ? [normaliser(v.identifiant)].filter(Boolean) : listeNumeros(v.identifiants));

/** Liste courte de numéros : les premiers, puis le reste en nombre. */
const resumeNumeros = (numeros: string[], nombre = 5) =>
    numeros.length > nombre ? `${numeros.slice(0, nombre).join(', ')} et ${numeros.length - nombre} autre(s)` : numeros.join(', ');

/** Règles du serveur (`DemandeDerogationController::choix`, `storeLien`, `DemandeParDerogation::creerLien`). */
const construireSchema = (contexte: Pick<ContexteDerogation, 'duree' | 'etudiantsMax'>) =>
    z
        .object({
            volet: z.string().min(1, 'Choisissez le type de demande.'),
            mode: z.enum(['saisie', 'lien', ''] as const),
            portee: z.enum(['un', 'plusieurs', ''] as const),
            etudiant: z.string(),
            identifiant: z.string(),
            identifiants: z.string(),
            motif: z.string().trim().min(1, 'Le motif de la dérogation est obligatoire.').max(2000, '2 000 caractères au maximum.'),
            duree: z.string().trim(),
        })
        .superRefine((v, ctx) => {
            const erreur = (champ: keyof Valeurs, message: string) => ctx.addIssue({ code: 'custom', path: [champ], message });
            if (!v.mode) erreur('mode', 'Choisissez comment la demande sera remplie.');
            if (v.mode === 'saisie' && v.volet === 'readmission' && !v.etudiant) erreur('etudiant', 'Choisissez l’ancien résident concerné.');
            if (v.mode !== 'lien') return;
            if (!v.portee) erreur('portee', 'Choisissez pour qui est le lien.');
            if (v.portee === 'un') {
                const numero = normaliser(v.identifiant);
                if (!numero) erreur('identifiant', 'Saisissez le matricule ou le numéro de table de l’étudiant.');
                else if (!FORMAT_NUMERO.test(numero)) erreur('identifiant', `Numéro non valide : ${MESSAGE_FORMAT}.`);
            }
            if (v.portee === 'plusieurs') {
                const numeros = listeNumeros(v.identifiants);
                const invalides = numeros.filter((numero) => !FORMAT_NUMERO.test(numero));
                if (numeros.length < 2) erreur('identifiants', 'Saisissez au moins deux numéros, ou choisissez « Un seul étudiant ».');
                else if (numeros.length > contexte.etudiantsMax) erreur('identifiants', `${contexte.etudiantsMax} étudiants au plus pour un même lien.`);
                else if (invalides.length) erreur('identifiants', `Numéro non valide : ${resumeNumeros(invalides)} (${MESSAGE_FORMAT}).`);
            }
            const heures = Number(v.duree);
            if (!Number.isInteger(heures) || heures < contexte.duree.min || heures > contexte.duree.max)
                erreur('duree', `Indiquez une durée entière entre ${contexte.duree.min} et ${contexte.duree.max} heures (30 jours).`);
        });

const STATUTS: Record<LienEnvoye['statut'], { libelle: string; variante: 'success' | 'neutral' | 'warning' | 'danger' | 'info' }> = {
    en_attente: { libelle: 'En attente', variante: 'info' },
    utilise: { libelle: 'Utilisé', variante: 'success' },
    revoque: { libelle: 'Annulé', variante: 'neutral' },
    expire: { libelle: 'Expiré', variante: 'warning' },
};

/** Destinataires d'un lien : le numéro, ou le nombre d'étudiants. */
const destinataires = (lien: Pick<LienEnvoye, 'identifiants'>) =>
    lien.identifiants.length === 1 ? `N° ${lien.identifiants[0]}` : lien.identifiants.length ? `${lien.identifiants.length} étudiants` : '—';

/**
 * Bouton « Demande par dérogation » de la liste des demandes (docs/notes/demande-par-derogation.md) : intégration d'un
 * étudiant qui n'a déposé aucune demande, une fois les dépôts clos. Une première fenêtre annonce où ira la demande ; le
 * formulaire s'ouvre avec « D'accord ». 1. type de demande et qui la remplit (saisie par l'agent, ou lien pour un ou
 * plusieurs étudiants) ; 2. ancien résident (saisie d'une réadmission) ou numéros du lien, motif ; 3. confirmation.
 */
export function DemandeDerogationDialog({ contexte, ouvert, onClose }: { contexte: ContexteDerogation; ouvert: boolean; onClose: () => void }) {
    const [accepte, setAccepte] = useState(false);
    useEffect(() => {
        if (ouvert) setAccepte(false);
    }, [ouvert]);

    return (
        <>
            <AvisDestination contexte={contexte} ouvert={ouvert && !accepte} onClose={onClose} onAccepter={() => setAccepte(true)} />
            <FormulaireDerogation contexte={contexte} ouvert={ouvert && accepte} onClose={onClose} />
        </>
    );
}

/** Première fenêtre : destination de la demande selon le niveau de chaque volet ; « D'accord » ouvre le formulaire. */
function AvisDestination({ contexte, ouvert, onClose, onAccepter }: { contexte: ContexteDerogation; ouvert: boolean; onClose: () => void; onAccepter: () => void }) {
    const avecDestination = contexte.volets.filter((volet) => volet.destination);
    // Même destination pour tous les volets : un seul message.
    const unique = new Set(avecDestination.map((volet) => volet.destination)).size <= 1;

    return (
        <Dialog open={ouvert} onOpenChange={(etat) => !etat && onClose()}>
            <DialogContent className="max-w-lg">
                <DialogHeader>
                    <div className="flex items-start gap-3">
                        <span className="flex size-10 shrink-0 items-center justify-center rounded-brand bg-soft text-primary" aria-hidden>
                            <Info {...ICON} />
                        </span>
                        <div className="min-w-0">
                            <DialogTitle>Demande par dérogation</DialogTitle>
                            <DialogDescription>{contexte.campagne.libelle}</DialogDescription>
                        </div>
                    </div>
                </DialogHeader>
                <DialogBody className="space-y-3">
                    {unique ? (
                        <p className="text-sm text-gray-900">{avecDestination[0]?.destination}</p>
                    ) : (
                        avecDestination.map((volet) => (
                            <p key={volet.value} className="text-sm text-gray-900">
                                <span className="font-medium">{volet.label} :</span> {volet.destination}
                            </p>
                        ))
                    )}
                </DialogBody>
                <DialogFooter>
                    <Button type="button" variant="outline" onClick={onClose} className="font-medium">
                        Annuler
                    </Button>
                    <Button type="button" onClick={onAccepter} className="font-medium" autoFocus>
                        <Check {...ICON} />
                        D’accord
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function FormulaireDerogation({ contexte, ouvert, onClose }: { contexte: ContexteDerogation; ouvert: boolean; onClose: () => void }) {
    const schema = useMemo(() => construireSchema(contexte), [contexte]);
    const [etape, setEtape] = useState(0);
    const [atteinte, setAtteinte] = useState(0);
    const [erreurServeur, setErreurServeur] = useState<string | null>(null);
    const [lienCree, setLienCree] = useState(false);
    // Réadmission proposée seulement avec l'accès à la recherche des anciens résidents.
    const volets = contexte.volets.filter((item) => item.value !== 'readmission' || contexte.urls.etudiants);
    const premierVolet = volets.find((volet) => volet.destination)?.value ?? '';
    const modeParDefaut = contexte.urls.preparer ? 'saisie' : contexte.urls.lien ? 'lien' : '';
    const valeursInitiales: Valeurs = {
        volet: premierVolet,
        mode: modeParDefaut,
        portee: '',
        etudiant: '',
        identifiant: '',
        identifiants: '',
        motif: '',
        duree: String(contexte.duree.defaut),
    };
    const {
        control,
        register,
        handleSubmit,
        reset,
        setError,
        setValue,
        trigger,
        formState: { errors, isSubmitting },
    } = useForm<Valeurs>({ resolver: zodResolver(schema), mode: 'onTouched', defaultValues: valeursInitiales });
    const valeurs = useWatch({ control });
    const volet = contexte.volets.find((item) => item.value === valeurs.volet);
    const readmission = valeurs.volet === 'readmission';
    const lien = valeurs.mode === 'lien';
    const numerosLien = numerosDuLien({ portee: valeurs.portee ?? '', identifiant: valeurs.identifiant ?? '', identifiants: valeurs.identifiants ?? '' });

    // Anciens résidents proposés pour la saisie d'une réadmission : recherche côté serveur (nom, matricule, téléphone).
    const [recherche, setRecherche] = useState('');
    const [residents, setResidents] = useState<AncienResident[]>([]);
    const [chargement, setChargement] = useState(false);
    const [choisi, setChoisi] = useState<AncienResident | null>(null);
    const rechercheResidents = ouvert && readmission && valeurs.mode === 'saisie' && !!contexte.urls.etudiants;
    useEffect(() => {
        if (!rechercheResidents || !contexte.urls.etudiants) return;
        const adresse = contexte.urls.etudiants;
        const controleur = new AbortController();
        const minuterie = window.setTimeout(() => {
            setChargement(true);
            const url = new URL(adresse, window.location.origin);
            url.searchParams.set('q', recherche.trim());
            fetch(url, { headers: { Accept: 'application/json' }, signal: controleur.signal })
                .then((reponse) => (reponse.ok ? reponse.json() : { data: [] }))
                .then((corps: { data: AncienResident[] }) => setResidents(corps.data))
                .catch(() => undefined)
                .finally(() => setChargement(false));
        }, 300);
        return () => {
            window.clearTimeout(minuterie);
            controleur.abort();
        };
    }, [rechercheResidents, recherche, contexte.urls.etudiants]);

    useEffect(() => {
        if (!ouvert) return;
        reset(valeursInitiales);
        setEtape(0);
        setAtteinte(0);
        setErreurServeur(null);
        setLienCree(false);
        setRecherche('');
        setChoisi(null);
        // Réinitialisation à chaque ouverture seulement.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [ouvert]);

    const suivant = async () => {
        if (!(await trigger(CHAMPS_ETAPES[etape]))) return;
        setEtape(etape + 1);
        setAtteinte(Math.max(atteinte, etape + 1));
    };

    const onSubmit = (v: Valeurs) => {
        const url = v.mode === 'lien' ? contexte.urls.lien : contexte.urls.preparer;
        if (!url) return;
        setErreurServeur(null);
        const commun = { campagne: contexte.campagne.id, volet: v.volet, motif: v.motif.trim() };
        return envoyer(
            url,
            v.mode === 'lien' ? { ...commun, identifiants: numerosDuLien(v), duree: Number(v.duree) } : { ...commun, etudiant: v.volet === 'readmission' ? v.etudiant : null },
            {
                // Lien : la page revient avec le lien créé, montré dans la fenêtre ; saisie : le formulaire s'ouvre.
                onSuccess: () => (v.mode === 'lien' ? setLienCree(true) : undefined),
                onError: (erreurs) => {
                    // Erreurs sur la liste des numéros : sous le champ du numéro unique, ou sous la liste.
                    const champ = v.portee === 'un' ? 'identifiant' : 'identifiants';
                    const reparties = Object.fromEntries(Object.entries(erreurs).map(([cle, message]) => [cle.startsWith('identifiants') ? champ : cle, message]));
                    setErreurServeur(repartirErreurs(reparties, CHAMPS_ETAPES, setError, setEtape));
                },
            },
        );
    };

    const copier = (url: string) =>
        navigator.clipboard
            .writeText(url)
            .then(() => toast.success('Lien copié.'))
            .catch(() => toast.error('Copie impossible : sélectionnez le lien pour le copier.'));

    const derniere = etape === ETAPES.length - 1;
    const resultat = lienCree && contexte.dernierLien;
    const nombreCree = contexte.dernierLien?.identifiants.length ?? 0;

    return (
        <Dialog open={ouvert} onOpenChange={(etat) => !etat && !isSubmitting && onClose()}>
            <DialogContent className="max-w-2xl">
                <form
                    onSubmit={handleSubmit(onSubmit, (fautes) => setEtape(Math.max(0, CHAMPS_ETAPES.findIndex((champs) => champs.some((champ) => fautes[champ])))))}
                    noValidate
                    className="flex min-h-0 flex-col"
                >
                    <DialogHeader>
                        <div className="flex items-start gap-3">
                            <span className="flex size-10 shrink-0 items-center justify-center rounded-brand bg-soft text-primary" aria-hidden>
                                <FilePlus2 {...ICON} />
                            </span>
                            <div className="min-w-0">
                                <DialogTitle>Demande par dérogation</DialogTitle>
                                <DialogDescription>
                                    {contexte.campagne.libelle}. {resultat ? 'Lien créé.' : `Étape ${etape + 1} sur ${ETAPES.length}.`}
                                </DialogDescription>
                            </div>
                        </div>
                    </DialogHeader>
                    {!resultat && <Stepper steps={ETAPES} current={etape} reached={atteinte} onStepClick={setEtape} />}

                    <DialogBody className="space-y-4">
                        {erreurServeur && <Encadre ton="danger">{erreurServeur}</Encadre>}

                        {resultat ? (
                            <>
                                <Encadre icone={<Check {...ICON} />}>
                                    Lien créé pour {nombreCree === 1 ? `l’étudiant n° ${contexte.dernierLien?.identifiants[0]}` : `${nombreCree} étudiants`}. Copiez-le maintenant : il n’est affiché
                                    qu’ici.
                                </Encadre>
                                <Field id="dd-lien" label="Lien à transmettre">
                                    <div className="flex gap-2">
                                        <Input id="dd-lien" readOnly value={contexte.dernierLien?.url ?? ''} onFocus={(event) => event.currentTarget.select()} className="h-10" />
                                        <Button type="button" variant="secondary" className="h-10 shrink-0 font-medium" onClick={() => copier(contexte.dernierLien?.url ?? '')}>
                                            <Copy {...ICON} />
                                            Copier
                                        </Button>
                                    </div>
                                </Field>
                            </>
                        ) : (
                            <>
                                {etape === 0 && (
                                    <>
                                        <Field id="dd-volet" label="Type de demande" required error={errors.volet?.message}>
                                            <div role="radiogroup" aria-label="Type de demande" className="grid gap-2 sm:grid-cols-2">
                                                {volets.map((item) => (
                                                    <ChoixCarte
                                                        key={item.value}
                                                        actif={valeurs.volet === item.value}
                                                        disabled={!item.destination}
                                                        onClick={() => {
                                                            setValue('volet', item.value, { shouldValidate: true });
                                                            setValue('etudiant', '');
                                                            setChoisi(null);
                                                        }}
                                                        titre={item.label}
                                                        description={item.value === 'readmission' ? 'Ancien résident, séjour précédent clôturé.' : undefined}
                                                        icone={<UserRound {...ICON} />}
                                                    />
                                                ))}
                                            </div>
                                        </Field>
                                        {volets.filter((item) => item.obstacle).map((item) => (
                                            <Encadre key={item.value} ton="warning">
                                                {item.label} : {item.obstacle}
                                            </Encadre>
                                        ))}
                                        {volet?.avertissement && <Encadre ton="warning">{volet.avertissement}</Encadre>}
                                        <Field id="dd-mode" label="Qui remplit la demande ?" required error={errors.mode?.message}>
                                            <div role="radiogroup" aria-label="Qui remplit la demande" className="grid gap-2 sm:grid-cols-2">
                                                {/* Chaque choix n'est affiché qu'avec l'accès à son action. */}
                                                {contexte.urls.preparer && (
                                                    <ChoixCarte
                                                        actif={valeurs.mode === 'saisie'}
                                                        onClick={() => setValue('mode', 'saisie', { shouldValidate: true })}
                                                        titre="Je saisis la demande"
                                                        icone={<PenLine {...ICON} />}
                                                    />
                                                )}
                                                {contexte.urls.lien && (
                                                    <ChoixCarte actif={lien} onClick={() => setValue('mode', 'lien', { shouldValidate: true })} titre="Générer un lien" icone={<Link2 {...ICON} />} />
                                                )}
                                            </div>
                                        </Field>
                                        {lien && (
                                            <Field id="dd-portee" label="Le lien est pour" required error={errors.portee?.message}>
                                                <div role="radiogroup" aria-label="Le lien est pour" className="grid gap-2 sm:grid-cols-2">
                                                    <ChoixCarte
                                                        actif={valeurs.portee === 'un'}
                                                        onClick={() => setValue('portee', 'un', { shouldValidate: true })}
                                                        titre="Un seul étudiant"
                                                        icone={<UserRound {...ICON} />}
                                                    />
                                                    <ChoixCarte
                                                        actif={valeurs.portee === 'plusieurs'}
                                                        onClick={() => setValue('portee', 'plusieurs', { shouldValidate: true })}
                                                        titre="Plusieurs étudiants"
                                                        icone={<Users {...ICON} />}
                                                    />
                                                </div>
                                            </Field>
                                        )}
                                    </>
                                )}

                                {etape === 1 && (
                                    <>
                                        {readmission && valeurs.mode === 'saisie' && (
                                            <Field id="dd-etudiant" label="Ancien résident" required error={errors.etudiant?.message} hint="Seuls les anciens résidents sans demande pour cette campagne et sans chambre sont proposés.">
                                                <Input
                                                    id="dd-etudiant"
                                                    type="search"
                                                    value={recherche}
                                                    onChange={(event) => setRecherche(event.target.value)}
                                                    placeholder="Rechercher par nom, matricule ou téléphone…"
                                                    icon={<Search />}
                                                    className="h-10"
                                                />
                                                <div role="radiogroup" aria-label="Ancien résident" className="mt-2 max-h-56 space-y-2 overflow-y-auto">
                                                    {chargement && residents.length === 0 ? (
                                                        <p className="flex items-center gap-2 text-sm text-muted">
                                                            <Loader2 {...ICON} className="animate-spin" /> Recherche…
                                                        </p>
                                                    ) : residents.length === 0 ? (
                                                        <p className="text-sm text-muted">Aucun ancien résident ne correspond.</p>
                                                    ) : (
                                                        residents.map((resident) => (
                                                            <ChoixCarte
                                                                key={resident.id}
                                                                actif={valeurs.etudiant === resident.id}
                                                                onClick={() => {
                                                                    setValue('etudiant', resident.id, { shouldValidate: true });
                                                                    setChoisi(resident);
                                                                }}
                                                                titre={resident.nom}
                                                                description={resident.matricule ? `Matricule ${resident.matricule}` : undefined}
                                                            />
                                                        ))
                                                    )}
                                                </div>
                                            </Field>
                                        )}
                                        {lien && valeurs.portee === 'un' && (
                                            <Field
                                                id="dd-identifiant"
                                                label="Matricule ou numéro de table"
                                                required
                                                error={errors.identifiant?.message}
                                                hint={readmission ? 'Celui de l’ancien résident. Il lui sera demandé avant l’ouverture du formulaire.' : 'Il sera demandé à l’étudiant avant l’ouverture du formulaire.'}
                                            >
                                                <Input id="dd-identifiant" autoComplete="off" placeholder="Ex. : 22ETU0145 ou 245678A" icon={<Hash />} invalid={!!errors.identifiant} {...register('identifiant')} />
                                            </Field>
                                        )}
                                        {lien && valeurs.portee === 'plusieurs' && (
                                            <Field
                                                id="dd-identifiants"
                                                label="Matricules ou numéros de table"
                                                required
                                                error={errors.identifiants?.message}
                                                hint={`Un numéro par ligne, ou séparés par des virgules.${readmission ? ' Anciens résidents uniquement.' : ''}`}
                                            >
                                                <Textarea id="dd-identifiants" rows={5} placeholder={'22ETU0145\n245678A\n…'} invalid={!!errors.identifiants} {...register('identifiants')} />
                                            </Field>
                                        )}
                                        <Field id="dd-motif" label="Motif de la dérogation" required error={errors.motif?.message}>
                                            <Textarea id="dd-motif" rows={3} maxLength={2000} placeholder="Ex. : décision du directeur du CROU, situation sociale…" invalid={!!errors.motif} {...register('motif')} />
                                        </Field>
                                        {lien && (
                                            <Field id="dd-duree" label="Validité du lien" required error={errors.duree?.message}>
                                                {/* Champ texte numérique : pas de flèches ; « heures » affiché dans le champ. */}
                                                <div className="sm:max-w-48">
                                                    <Input
                                                        id="dd-duree"
                                                        type="text"
                                                        inputMode="numeric"
                                                        autoComplete="off"
                                                        maxLength={3}
                                                        invalid={!!errors.duree}
                                                        className="pr-20"
                                                        trailing={<span className="pointer-events-none pr-2 text-sm text-muted">heures</span>}
                                                        onInput={(event) => (event.currentTarget.value = event.currentTarget.value.replace(/\D/g, ''))}
                                                        {...register('duree')}
                                                    />
                                                </div>
                                            </Field>
                                        )}
                                    </>
                                )}

                                {derniere && (
                                    <Lignes
                                        lignes={[
                                            ['Campagne', contexte.campagne.libelle],
                                            ['Type de demande', volet?.label ?? '—'],
                                            ['Remplie par', lien ? 'L’étudiant, par lien' : 'Vous, dans l’espace d’administration'],
                                            ...(readmission && !lien ? ([['Ancien résident', choisi?.nom ?? '—']] as [string, string][]) : []),
                                            ...(lien
                                                ? ([
                                                      numerosLien.length === 1 ? ['Étudiant', `N° ${numerosLien[0]}`] : ['Étudiants', `${numerosLien.length} : ${resumeNumeros(numerosLien, 10)}`],
                                                      ['Validité', `${valeurs.duree} heure(s)`],
                                                  ] as [string, string][])
                                                : []),
                                            ['Motif', valeurs.motif || '—'],
                                        ]}
                                    />
                                )}
                            </>
                        )}
                    </DialogBody>

                    <DialogFooter>
                        {resultat ? (
                            <Button type="button" onClick={onClose} className="font-medium">
                                Fermer
                            </Button>
                        ) : (
                            <>
                                {etape === 0 ? (
                                    <Button type="button" variant="outline" onClick={onClose} disabled={isSubmitting} className="font-medium">
                                        Annuler
                                    </Button>
                                ) : (
                                    <Button type="button" variant="outline" onClick={() => setEtape(etape - 1)} disabled={isSubmitting} className="font-medium">
                                        <ArrowLeft {...ICON} />
                                        Précédent
                                    </Button>
                                )}
                                {derniere ? (
                                    <Button key="envoyer" type="submit" disabled={isSubmitting} className="font-medium">
                                        {isSubmitting ? <Loader2 {...ICON} className="animate-spin" /> : lien ? <Link2 {...ICON} /> : <PenLine {...ICON} />}
                                        {lien ? 'Générer le lien' : 'Ouvrir le formulaire'}
                                    </Button>
                                ) : (
                                    <Button key="suivant" type="button" onClick={suivant} className="font-medium">
                                        Suivant
                                        <ArrowRight {...ICON} />
                                    </Button>
                                )}
                            </>
                        )}
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Liens de demande par dérogation de la campagne (30 derniers) : statut, échéance, annulation d'un lien en attente. */
export function LiensDerogationDialog({ liens, ouvert, onClose }: { liens: LienEnvoye[]; ouvert: boolean; onClose: () => void }) {
    const [aAnnuler, setAAnnuler] = useState<LienEnvoye | null>(null);
    const [annulation, setAnnulation] = useState(false);

    const annuler = () => {
        if (!aAnnuler?.url_revoquer) return;
        setAnnulation(true);
        router.delete(aAnnuler.url_revoquer, { preserveScroll: true, preserveState: true, onFinish: () => (setAnnulation(false), setAAnnuler(null)) });
    };

    return (
        <>
            <Dialog open={ouvert} onOpenChange={(etat) => !etat && onClose()}>
                <DialogContent className="max-w-3xl">
                    <DialogHeader>
                        <div className="flex items-start gap-3">
                            <span className="flex size-10 shrink-0 items-center justify-center rounded-brand bg-soft text-primary" aria-hidden>
                                <Link2 {...ICON} />
                            </span>
                            <div className="min-w-0">
                                <DialogTitle>Liens de demande par dérogation</DialogTitle>
                                <DialogDescription>Liens générés pour cette campagne, du plus récent au plus ancien.</DialogDescription>
                            </div>
                        </div>
                    </DialogHeader>
                    <DialogBody>
                        {liens.length === 0 ? (
                            <p className="text-sm text-muted">Aucun lien généré pour cette campagne.</p>
                        ) : (
                            <ul className="divide-y rounded-brand border">
                                {liens.map((lien) => (
                                    <li key={lien.id} className="flex flex-col gap-2 px-3 py-2.5 text-sm sm:flex-row sm:items-center">
                                        <div className="min-w-0 flex-1">
                                            <p className="text-gray-900">
                                                {destinataires(lien)} <span className="text-muted">· {lien.volet}</span>
                                            </p>
                                            {lien.identifiants.length > 1 && (
                                                <p className="truncate text-xs text-muted" title={lien.identifiants.join(', ')}>
                                                    {lien.deposees}/{lien.identifiants.length} demande(s) déposée(s) · {resumeNumeros(lien.identifiants)}
                                                </p>
                                            )}
                                            <p className="text-xs text-muted">
                                                Créé le {dateHeure(lien.created_at)}
                                                {lien.cree_par ? ` par ${lien.cree_par}` : ''} · expire le {dateHeure(lien.expire_at)}
                                            </p>
                                        </div>
                                        <Badge variant={STATUTS[lien.statut].variante} className="w-fit shrink-0">
                                            {STATUTS[lien.statut].libelle}
                                        </Badge>
                                        {lien.url_revoquer && (
                                            <Button type="button" variant="ghost" size="sm" className="shrink-0" onClick={() => setAAnnuler(lien)}>
                                                <Ban {...ICON} />
                                                Annuler
                                            </Button>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </DialogBody>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose} className="font-medium">
                            Fermer
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
            <ConfirmDialog
                open={aAnnuler !== null}
                onOpenChange={(etat) => !etat && !annulation && setAAnnuler(null)}
                title="Annuler ce lien ?"
                description={`Le lien (${aAnnuler ? destinataires(aAnnuler) : '—'}) ne pourra plus servir.`}
                confirmLabel="Annuler le lien"
                confirmIcon={<Ban className="size-4" aria-hidden />}
                danger
                processing={annulation}
                onConfirm={annuler}
            />
        </>
    );
}
