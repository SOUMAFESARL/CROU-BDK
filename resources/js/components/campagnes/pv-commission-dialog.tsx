import { useState, type FormEvent } from 'react';
import type { Classement } from '@/components/campagnes/liste-provisoire';
import { Button } from '@/components/ui/button';
import { Combobox } from '@/components/ui/combobox';
import { DatePicker } from '@/components/ui/date-picker';
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { MultiCombobox } from '@/components/ui/multi-combobox';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { TimePicker } from '@/components/ui/time-picker';
import { envoyer } from '@/lib/inertia-form';
import { dateFr, nombre } from '@/lib/text';

type Champ = {
    cle: string;
    libelle: string;
    type?: 'date' | 'time' | 'textarea' | 'nature' | 'utilisateur' | 'utilisateurs';
    requis?: boolean;
    lectureSeule?: boolean;
    indication?: string;
};

const sections: { titre: string; champs: Champ[] }[] = [
    {
        titre: 'Identification de la séance',
        champs: [
            { cle: 'etablissement', libelle: 'Établissement universitaire', lectureSeule: true },


            { cle: 'annee', libelle: 'Année universitaire', lectureSeule: true },
            { cle: 'objet', libelle: 'Objet de la réunion', requis: true },
            { cle: 'nature', libelle: 'Nature de la réunion', type: 'nature', requis: true },
            { cle: 'date', libelle: 'Date de la séance', type: 'date', requis: true },
            { cle: 'lieu', libelle: 'Lieu de la séance', requis: true },
            { cle: 'heure_debut', libelle: 'Heure de début', type: 'time', requis: true },
            { cle: 'heure_fin', libelle: 'Heure de fin', type: 'time', requis: true },
            { cle: 'president', libelle: 'Président de séance', type: 'utilisateur', requis: true },
            { cle: 'secretaire', libelle: 'Secrétaire de séance ou rapporteur', type: 'utilisateur', requis: true },
        ],
    },
    {
        titre: 'Contexte et participants',
        champs: [
            { cle: 'contexte', libelle: 'Contexte et objectifs', type: 'textarea', requis: true },
            { cle: 'presents', libelle: 'Membres présents', type: 'utilisateurs', requis: true },
            { cle: 'absents_excuses', libelle: 'Membres absents excusés', type: 'utilisateurs' },
            { cle: 'absents_non_excuses', libelle: 'Membres absents non excusés', type: 'utilisateurs' },
            { cle: 'invites', libelle: 'Personnes invitées', type: 'textarea', indication: 'Nom et qualité.' },
        ],
    },
    {
        titre: 'Délibérations de la commission',
        champs: [
            { cle: 'ordre_jour', libelle: 'Ordre du jour', type: 'textarea', requis: true },
            { cle: 'deroulement', libelle: 'Déroulement de la séance', type: 'textarea', indication: 'Ouverture, quorum, adoption du PV précédent et synthèse des échanges par point.' },
            { cle: 'decisions', libelle: 'Décisions et délibérations', type: 'textarea', indication: 'Référence, décision, mode d’adoption et résultat du vote, le cas échéant.' },
            { cle: 'recommandations', libelle: 'Recommandations et plan d’action', type: 'textarea', indication: 'Action, responsable et échéance.' },
            { cle: 'divers', libelle: 'Questions diverses', type: 'textarea' },
        ],
    },
];

type Validation = NonNullable<Classement['validationGroupee']>;

export function PvCommissionDialog({ validation, onClose }: { validation: Validation; onClose: () => void }) {
    const [pv, setPv] = useState<Record<string, string>>({
        objet: 'Validation de la liste provisoire des admissions',
        nature: 'ordinaire',
        date: validation.pv.date,
        lieu: validation.pv.etablissement,
    });
    const champsAutomatiques: Record<string, string> = {
        etablissement: validation.pv.etablissement,
        annee: validation.pv.annee,

    };
    const [membres, setMembres] = useState<Record<string, string[]>>({});
    /** Un membre déjà placé dans un autre groupe (présents, absents excusés, non excusés) n'est plus proposé. */
    const dansAutreGroupe = (groupe: string, utilisateur: string) =>
        Object.entries(membres).some(([cle, liste]) => cle !== groupe && liste.includes(utilisateur));
    const utilisateurs = validation.pv.utilisateurs;
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [submitting, setSubmitting] = useState(false);
    /** Campagne encore en cours : motif de sa terminaison, exigé pour valider le PV (le serveur le revérifie). */
    const [motifTerminaison, setMotifTerminaison] = useState('');

    async function soumettre(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (submitting || validation.blocage) return;

        setErrors({});
        if (validation.cloture && motifTerminaison.trim().length < 5) {
            setErrors({ motif_terminaison: motifTerminaison.trim() === '' ? 'Indiquez le motif de la terminaison de la campagne.' : 'Le motif doit contenir au moins 5 caractères.' });
            return;
        }
        setSubmitting(true);
        try {
            await envoyer(
                validation.url,
                { pv: { ...pv, ...membres }, ...(validation.cloture ? { motif_terminaison: motifTerminaison.trim() } : {}) },
                { onSuccess: onClose, onError: setErrors },
            );
        } finally {
            setSubmitting(false);
        }
    }

    return (
        <Dialog open onOpenChange={(open) => !open && !submitting && onClose()}>
            <DialogContent className="sm:max-w-3xl">
                <form onSubmit={soumettre} className="flex min-h-0 flex-col">
                    <DialogHeader>
                        <DialogTitle>Procès-verbal de la commission</DialogTitle>
                        <DialogDescription>Renseignez la séance avant de valider la liste provisoire des admissions.</DialogDescription>
                    </DialogHeader>
                    <DialogBody className="space-y-6">
                        <p id="pv-bilan" role={validation.blocage ? 'alert' : undefined}
                            className={validation.blocage ? 'rounded-brand bg-amber-50 p-3 text-sm text-amber-900' : 'rounded-brand bg-soft p-3 text-sm'}>
                            {validation.blocage
                                ? validation.blocage
                                : `${nombre(validation.validees)} demande(s) à valider et ${nombre(validation.attente ?? 0)} en file d’attente selon le classement.`}
                        </p>
                        {validation.cloture && (
                            // Campagne encore en cours : elle doit être close avant la validation du PV (terminée à l'instant, avec un motif).
                            <div className="space-y-3">
                                <p role="status" className="rounded-brand border border-amber-200 bg-amber-50 px-3.5 py-3 text-sm text-amber-900">
                                    La campagne est encore en cours : sa clôture est prévue le {dateFr(validation.cloture)}. Pour valider le procès-verbal maintenant, elle
                                    sera close à l’instant : plus aucune demande ne sera acceptée.
                                </p>
                                <Field id="pv-motif-terminaison" label="Motif de la terminaison" required error={errors.motif_terminaison} hint="5 à 1 000 caractères.">
                                    <Textarea
                                        id="pv-motif-terminaison"
                                        rows={3}
                                        maxLength={1000}
                                        invalid={!!errors.motif_terminaison}
                                        value={motifTerminaison}
                                        onChange={(event) => setMotifTerminaison(event.target.value)}
                                    />
                                </Field>
                            </div>
                        )}
                        {Object.keys(errors).some((cle) => cle !== 'motif_terminaison') && (
                            <div role="alert" className="rounded-brand bg-red-50 p-3 text-sm text-red-700">
                                {errors.validation ?? errors.pv ?? Object.entries(errors).find(([cle]) => cle !== 'motif_terminaison')?.[1]}
                            </div>
                        )}
                        {sections.map(({ titre, champs }) => (
                            <fieldset key={titre} className="grid gap-4 rounded-brand border p-4 sm:grid-cols-2">
                                <legend className="px-1 text-sm font-semibold">{titre}</legend>
                                {champs.map((champ) => {
                                    const id = `pv-${champ.cle}`;
                                    const value = champ.lectureSeule ? champsAutomatiques[champ.cle] : (pv[champ.cle] ?? '');
                                    const selection = membres[champ.cle] ?? [];
                                    const erreur = errors[`pv.${champ.cle}`] ?? Object.entries(errors)
                                        .find(([key]) => key.startsWith(`pv.${champ.cle}.`))?.[1];
                                    const changer = (value: string) => setPv((prev) => ({ ...prev, [champ.cle]: value }));
                                    return (
                                        <div key={champ.cle} className={champ.type === 'textarea' || champ.type === 'utilisateurs' ? 'sm:col-span-2' : undefined}>
                                            <Field id={id} label={champ.libelle} required={champ.requis} hint={champ.indication} error={erreur}>
                                                {champ.type === 'utilisateur' ? (
                                                    <Combobox id={id} value={value} onChange={changer} options={utilisateurs}
                                                        placeholder="Sélectionner un utilisateur" searchPlaceholder="Rechercher un utilisateur…" invalid={!!erreur} />
                                                ) : champ.type === 'utilisateurs' ? (
                                                    <MultiCombobox id={id} value={selection}
                                                        options={utilisateurs.filter((option) => !dansAutreGroupe(champ.cle, option.value))}
                                                        onChange={(liste) => setMembres((prev) => ({ ...prev, [champ.cle]: liste }))}
                                                        placeholder="Sélectionner des utilisateurs" searchPlaceholder="Rechercher un utilisateur…" invalid={!!erreur} />
                                                ) : champ.type === 'textarea' ? (
                                                    <Textarea id={id} value={value} onChange={(event) => changer(event.target.value)} required={champ.requis}
                                                        rows={2} maxLength={10000} invalid={!!erreur} />
                                                ) : champ.type === 'nature' ? (
                                                    <Select value={value} onValueChange={changer} required>
                                                        <SelectTrigger id={id} invalid={!!erreur}>
                                                            <SelectValue placeholder="Sélectionner la nature" />
                                                        </SelectTrigger>
                                                        <SelectContent>
                                                            <SelectItem value="ordinaire">Ordinaire</SelectItem>
                                                            <SelectItem value="extraordinaire">Extraordinaire</SelectItem>
                                                        </SelectContent>
                                                    </Select>
                                                ) : champ.type === 'date' ? (
                                                    <DatePicker id={id} value={value} onChange={changer} invalid={!!erreur} />
                                                ) : champ.type === 'time' ? (
                                                    <TimePicker id={id} value={value} onChange={changer} invalid={!!erreur} />
                                                ) : (
                                                    <Input id={id} type="text" value={value} onChange={(event) => changer(event.target.value)} required={champ.requis}
                                                        readOnly={champ.lectureSeule} maxLength={255} invalid={!!erreur}
                                                        className={champ.lectureSeule ? 'cursor-default bg-surface text-muted focus:border-gray-300 focus:ring-0' : undefined} />
                                                )}
                                            </Field>
                                        </div>
                                    );
                                })}
                            </fieldset>
                        ))}
                    </DialogBody>
                    <DialogFooter>
                        <Button type="button" variant="outline" disabled={submitting} onClick={onClose}>Annuler</Button>
                        <Button type="submit" disabled={submitting || !!validation.blocage} aria-describedby="pv-bilan">
                            {submitting ? 'Validation en cours…' : validation.cloture ? 'Terminer la campagne et tout valider' : 'Enregistrer le PV et tout valider'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
