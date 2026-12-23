import { zodResolver } from '@hookform/resolvers/zod';
import { Check, Gavel, IdCard, Loader2, Lock, Phone } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { useForm } from 'react-hook-form';
import { FormulaireMotDePasse } from '@/components/auth/formulaire-mot-de-passe';
import { HistoriqueSanctions, NoteConduite, type Conduite } from '@/components/etudiant/conduite';
import { ICON } from '@/components/layout/app-sidebar';
import { EtudiantLayout } from '@/components/layout/etudiant-layout';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { envoyer } from '@/lib/inertia-form';
import { avecFormatTelephone, formatTelephone, PROPS_TELEPHONE } from '@/lib/telephone';
import { cn } from '@/lib/utils';
import {
    coordonneesSchema,
    type Coordonnees,
    type ReglesMotDePasse,
} from '@/schemas/etudiant-profil';

type Onglet = 'identite' | 'conduite' | 'coordonnees' | 'securite';

type ProfilProps = {
    onglet: Onglet;
    etudiant: {
        nom: string | null;
        nomFamille: string | null;
        prenoms: string | null;
        initiales: string;
        matricule: string | null;
        numeroEtudiant: string | null;
        genre: string | null;
        dateNaissance: string | null;
        lieuNaissance: string | null;
        nationalite: string | null;
        filiere: string | null;
        niveauActuel: string | null;
        email1: string | null;
    };
    /** Note de conduite et historique des retraits de points. */
    conduite: Conduite;
    coordonnees: Coordonnees;
    reglesMotDePasse: ReglesMotDePasse;
    urls: { coordonnees: string; motDePasse: string };
};

const ONGLETS: { cle: Onglet; libelle: string; icone: typeof IdCard }[] = [
    { cle: 'identite', libelle: 'Identité', icone: IdCard },
    { cle: 'conduite', libelle: 'Ma conduite', icone: Gavel },
    { cle: 'coordonnees', libelle: 'Coordonnées', icone: Phone },
    { cle: 'securite', libelle: 'Sécurité', icone: Lock },
];

/** Page « Mon profil » : identité en lecture seule, coordonnées et mot de passe modifiables. */
export default function Profil({ onglet, etudiant, conduite, coordonnees, reglesMotDePasse, urls }: ProfilProps) {
    const [actif, setActif] = useState<Onglet>(onglet);

    // L'onglet ouvert reste dans l'URL (?onglet=…) pour le partage et le retour arrière.
    const changerOnglet = (valeur: string) => {
        setActif(valeur as Onglet);
        const url = new URL(window.location.href);
        url.searchParams.set('onglet', valeur);
        window.history.replaceState(window.history.state, '', url);
    };

    return (
        <EtudiantLayout title="Mon profil">
            <div className="flex w-full flex-col gap-5">
                <header className="flex items-center gap-4 rounded-brand border bg-white p-4 md:p-5">
                    <span aria-hidden className="grid size-14 shrink-0 place-items-center rounded-full bg-primary text-lg font-medium text-white">
                        {etudiant.initiales}
                    </span>
                    <div className="min-w-0">
                        <p className="text-xs text-muted">Compte étudiant</p>
                        <h1 className="truncate text-lg font-medium text-gray-900">{etudiant.nom ?? 'Étudiant'}</h1>
                        <p className="flex flex-wrap gap-x-3 text-sm text-muted">
                            {etudiant.matricule && <span>{etudiant.matricule}</span>}
                            {etudiant.email1 && <span className="truncate">{etudiant.email1}</span>}
                        </p>
                    </div>
                </header>

                <Tabs value={actif} onValueChange={changerOnglet}>
                    <TabsList mobileGrid aria-label="Rubriques du profil" className="bg-white px-1">
                        {ONGLETS.map(({ cle, libelle, icone: Icone }) => (
                            <TabsTrigger key={cle} value={cle}>
                                <Icone {...ICON} />
                                {libelle}
                            </TabsTrigger>
                        ))}
                    </TabsList>

                    <TabsContent value="identite">
                        <Panneau surtitre="Identité" titre="Informations personnelles">
                            <Identite etudiant={etudiant} />
                        </Panneau>
                    </TabsContent>
                    <TabsContent value="conduite">
                        <Panneau surtitre="Ma conduite" titre="Note de conduite et retraits de points">
                            <div className="flex flex-col gap-5">
                                <NoteConduite conduite={conduite} />
                                <div>
                                    <h3 className="mb-2 text-sm font-medium text-gray-900">Historique</h3>
                                    <HistoriqueSanctions sanctions={conduite.sanctions} />
                                </div>
                            </div>
                        </Panneau>
                    </TabsContent>
                    <TabsContent value="coordonnees">
                        <Panneau surtitre="Coordonnées" titre="Comment vous joindre">
                            <FormulaireCoordonnees valeurs={coordonnees} email1={etudiant.email1} url={urls.coordonnees} />
                        </Panneau>
                    </TabsContent>
                    <TabsContent value="securite">
                        <Panneau surtitre="Sécurité" titre="Modifier mon mot de passe">
                            <FormulaireMotDePasse regles={reglesMotDePasse} url={urls.motDePasse} errorBag="passwordChange" />
                        </Panneau>
                    </TabsContent>
                </Tabs>
            </div>
        </EtudiantLayout>
    );
}

function Panneau({ surtitre, titre, children }: { surtitre: string; titre: string; children: ReactNode }) {
    return (
        <section className="rounded-brand border bg-white p-4 md:p-6">
            <p className="text-xs text-muted">{surtitre}</p>
            <h2 className="mb-5 text-base font-medium text-gray-900">{titre}</h2>
            {children}
        </section>
    );
}

function Identite({ etudiant }: { etudiant: ProfilProps['etudiant'] }) {
    const lignes: [string, string | null][] = [
        ['Nom', etudiant.nomFamille],
        ['Prénoms', etudiant.prenoms],
        ['Matricule', etudiant.matricule],
        ['Numéro étudiant', etudiant.numeroEtudiant],
        ['Genre', etudiant.genre],
        ['Date de naissance', etudiant.dateNaissance],
        ['Lieu de naissance', etudiant.lieuNaissance],
        ['Nationalité', etudiant.nationalite],
        ['Filière', etudiant.filiere],
        ['Niveau d\'études actuel', etudiant.niveauActuel],
        ['E-mail principal', etudiant.email1],
    ];

    return (
        <div className="flex flex-col gap-5">
            <dl className="grid gap-x-6 gap-y-4 sm:grid-cols-2">
                {lignes.map(([libelle, valeur]) => (
                    <div key={libelle} className="min-w-0 border-b pb-3">
                        <dt className="text-xs text-muted">{libelle}</dt>
                        <dd className={cn('mt-0.5 text-sm break-words', valeur ? 'text-gray-900' : 'text-gray-400')}>{valeur || 'Non renseigné'}</dd>
                    </div>
                ))}
            </dl>
        </div>
    );
}

const CHAMPS_COORDONNEES = ['telephone1', 'telephone2', 'email2'] as const;

function FormulaireCoordonnees({ valeurs, email1, url }: { valeurs: Coordonnees; email1: string | null; url: string }) {
    const {
        register,
        handleSubmit,
        setError,
        formState: { errors, isSubmitting },
    } = useForm<Coordonnees>({
        resolver: zodResolver(coordonneesSchema),
        defaultValues: { ...valeurs, telephone1: formatTelephone(valeurs.telephone1), telephone2: formatTelephone(valeurs.telephone2) },
        mode: 'onTouched',
    });

    const envoyerCoordonnees = handleSubmit((donnees) =>
        envoyer<Coordonnees>(url, donnees, { method: 'patch', setError, champs: CHAMPS_COORDONNEES }),
    );

    return (
        <form onSubmit={envoyerCoordonnees} noValidate className="flex flex-col gap-4">
            <Field id="telephone1" label="Téléphone principal" required error={errors.telephone1?.message}>
                <Input
                    id="telephone1"
                    {...PROPS_TELEPHONE}
                    invalid={!!errors.telephone1}
                    aria-describedby={errors.telephone1 ? 'telephone1-error' : undefined}
                    {...avecFormatTelephone(register('telephone1'))}
                />
            </Field>
            <Field id="telephone2" label="Téléphone secondaire" error={errors.telephone2?.message}>
                <Input
                    id="telephone2"
                    {...PROPS_TELEPHONE}
                    placeholder="Facultatif"
                    invalid={!!errors.telephone2}
                    aria-describedby={errors.telephone2 ? 'telephone2-error' : undefined}
                    {...avecFormatTelephone(register('telephone2'))}
                />
            </Field>
            <Field
                id="email2"
                label="E-mail secondaire"
                error={errors.email2?.message}
                hint={`L’e-mail principal (${email1 || 'non renseigné'}) sert à la connexion et ne peut pas être modifié ici.`}
            >
                <Input
                    id="email2"
                    type="email"
                    inputMode="email"
                    autoComplete="email"
                    maxLength={255}
                    placeholder="exemple@email.com"
                    invalid={!!errors.email2}
                    aria-describedby={errors.email2 ? 'email2-error' : 'email2-hint'}
                    {...register('email2')}
                />
            </Field>
            <div className="flex justify-end pt-1">
                <Button type="submit" disabled={isSubmitting} className="w-full font-medium sm:w-auto">
                    {isSubmitting ? <Loader2 {...ICON} className="animate-spin" /> : <Check {...ICON} />}
                    Enregistrer mes coordonnées
                </Button>
            </div>
        </form>
    );
}
