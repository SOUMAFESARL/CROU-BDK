import { zodResolver } from "@hookform/resolvers/zod";
import {
    ArrowLeft,
    ArrowRight,
    CalendarCheck,
    CalendarX,
    Loader2,
    PauseCircle,
} from "lucide-react";
import { useEffect, useMemo, useState } from "react";
import { Controller, useForm, useWatch } from "react-hook-form";
import { z } from "zod";
import { ICON } from "@/components/layout/app-sidebar";
import { Button } from "@/components/ui/button";
import { DatePicker } from "@/components/ui/date-picker";
import {
    Dialog,
    DialogBody,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from "@/components/ui/dialog";
import { Field } from "@/components/ui/field";
import { Stepper } from "@/components/ui/stepper";
import { Textarea } from "@/components/ui/textarea";
import {
    aujourdhui,
    ChoixCarte,
    Encadre,
    Lignes,
    repartirErreurs,
} from "@/components/vie-residentielle/shared";
import { envoyer } from "@/lib/inertia-form";
import { formatDate, nomCampagne, type CampagneItem } from "./types";

type Valeurs = { modifier_date: boolean; periode_fin: string; motif: string };

const ETAPES = ["Date de clôture", "Motif"];
const CHAMPS_ETAPES: (keyof Valeurs)[][] = [
    ["modifier_date", "periode_fin"],
    ["motif"],
];

/** Règles du serveur (`suspendreCampagne`) : motif obligatoire ; nouvelle clôture entre l'ouverture et aujourd'hui. */
const construireSchema = (debut: string | null, jour: string) =>
    z
        .object({
            modifier_date: z.boolean(),
            periode_fin: z.string(),
            motif: z
                .string()
                .trim()
                .min(1, "Indiquez le motif de la suspension.")
                .min(5, "Le motif doit contenir au moins 5 caractères.")
                .max(1000, "1 000 caractères au maximum."),
        })
        .superRefine((v, ctx) => {
            if (!v.modifier_date) return;
            if (!v.periode_fin)
                ctx.addIssue({
                    code: "custom",
                    path: ["periode_fin"],
                    message: "Choisissez la nouvelle date de clôture.",
                });
            else if (v.periode_fin > jour)
                ctx.addIssue({
                    code: "custom",
                    path: ["periode_fin"],
                    message: "La date ne peut pas dépasser la date du jour.",
                });
            else if (debut && v.periode_fin < debut.slice(0, 10))
                ctx.addIssue({
                    code: "custom",
                    path: ["periode_fin"],
                    message: `La date ne peut pas précéder l’ouverture (${formatDate(debut)}).`,
                });
        });

type Props = {
    /** Campagne à suspendre ; null ferme la fenêtre. */
    campagne: CampagneItem | null;
    onClose: () => void;
};

/**
 * Suspension d'une campagne en deux étapes : proposition d'avancer la date de clôture (au plus tard aujourd'hui),
 * puis motif obligatoire. La page de connexion ne propose plus le lien de demande de cette campagne.
 */
export function SuspendreCampagneDialog({ campagne, onClose }: Props) {
    const jour = aujourdhui();
    const debut = campagne?.periode_debut ?? null;
    // Une campagne pas encore ouverte ne peut pas voir sa clôture avancée (elle serait avant l'ouverture).
    const dateModifiable = debut === null || debut.slice(0, 10) <= jour;
    const schema = useMemo(() => construireSchema(debut, jour), [debut, jour]);
    const [etape, setEtape] = useState(0);
    const [atteinte, setAtteinte] = useState(0);
    const [erreurServeur, setErreurServeur] = useState<string | null>(null);
    const {
        control,
        register,
        handleSubmit,
        reset,
        setError,
        setValue,
        trigger,
        formState: { errors, isSubmitting },
    } = useForm<Valeurs>({
        resolver: zodResolver(schema),
        mode: "onTouched",
        defaultValues: { modifier_date: false, periode_fin: jour, motif: "" },
    });
    const modifierDate = useWatch({ control, name: "modifier_date" });
    const periodeFin = useWatch({ control, name: "periode_fin" });

    useEffect(() => {
        if (campagne) {
            reset({ modifier_date: false, periode_fin: jour, motif: "" });
            setEtape(0);
            setAtteinte(0);
            setErreurServeur(null);
        }
    }, [campagne, jour, reset]);

    const suivant = async () => {
        if (!(await trigger(CHAMPS_ETAPES[0]))) return;
        setEtape(1);
        setAtteinte(1);
    };

    const onSubmit = (valeurs: Valeurs) => {
        if (!campagne?.urls.suspendre) return;
        setErreurServeur(null);
        return envoyer(
            campagne.urls.suspendre,
            {
                motif: valeurs.motif.trim(),
                periode_fin: valeurs.modifier_date ? valeurs.periode_fin : null,
            },
            {
                method: "patch",
                onSuccess: onClose,
                onError: (erreurs) =>
                    setErreurServeur(
                        repartirErreurs(
                            erreurs,
                            CHAMPS_ETAPES,
                            setError,
                            setEtape,
                        ),
                    ),
            },
        );
    };

    return (
        <Dialog
            open={campagne !== null}
            onOpenChange={(ouvert) => !ouvert && !isSubmitting && onClose()}
        >
            <DialogContent className="max-w-xl">
                <form
                    onSubmit={handleSubmit(onSubmit, (fautes) =>
                        setEtape(
                            Math.max(
                                0,
                                CHAMPS_ETAPES.findIndex((champs) =>
                                    champs.some((champ) => fautes[champ]),
                                ),
                            ),
                        ),
                    )}
                    noValidate
                    className="flex min-h-0 flex-col"
                >
                    <DialogHeader>
                        <div className="flex items-start gap-3">
                            <span
                                className="flex size-10 shrink-0 items-center justify-center rounded-brand bg-soft text-primary"
                                aria-hidden
                            >
                                <PauseCircle {...ICON} />
                            </span>
                            <div className="min-w-0">
                                <DialogTitle>Suspendre la campagne</DialogTitle>
                                <DialogDescription>
                                    {campagne &&
                                        `« ${nomCampagne(campagne)} ». `}
                                    Étape {etape + 1} sur {ETAPES.length}.
                                </DialogDescription>
                            </div>
                        </div>
                    </DialogHeader>
                    <Stepper
                        steps={ETAPES}
                        current={etape}
                        reached={atteinte}
                        onStepClick={setEtape}
                    />
                    <DialogBody className="space-y-4">
                        {erreurServeur && (
                            <Encadre ton="danger">{erreurServeur}</Encadre>
                        )}

                        {etape === 0 && campagne && (
                            <>
                                <Lignes
                                    lignes={[
                                        [
                                            "Ouverture",
                                            formatDate(campagne.periode_debut),
                                        ],
                                        [
                                            "Clôture actuelle",
                                            formatDate(campagne.periode_fin),
                                        ],
                                    ]}
                                />
                                {dateModifiable ? (
                                    <>
                                        <div
                                            role="radiogroup"
                                            aria-label="Date de clôture"
                                            className="grid gap-2 sm:grid-cols-2"
                                        >
                                            <ChoixCarte
                                                actif={!modifierDate}
                                                onClick={() =>
                                                    setValue(
                                                        "modifier_date",
                                                        false,
                                                        {
                                                            shouldValidate: true,
                                                        },
                                                    )
                                                }
                                                titre="Conserver la date"
                                                description={`Clôture le ${formatDate(campagne.periode_fin)}.`}
                                                icone={
                                                    <CalendarCheck {...ICON} />
                                                }
                                            />
                                            <ChoixCarte
                                                actif={modifierDate}
                                                onClick={() =>
                                                    setValue(
                                                        "modifier_date",
                                                        true,
                                                        {
                                                            shouldValidate: true,
                                                        },
                                                    )
                                                }
                                                titre="Avancer la clôture"
                                                description="Au plus tard à la date du jour."
                                                icone={<CalendarX {...ICON} />}
                                            />
                                        </div>
                                        {modifierDate && (
                                            <Field
                                                id="suspension-periode_fin"
                                                label="Nouvelle date de clôture"
                                                required
                                                error={
                                                    errors.periode_fin?.message
                                                }
                                                hint={`Entre le ${formatDate(campagne.periode_debut)} et aujourd’hui (${formatDate(jour)}).`}
                                            >
                                                <Controller
                                                    control={control}
                                                    name="periode_fin"
                                                    render={({ field }) => (
                                                        <DatePicker
                                                            id="suspension-periode_fin"
                                                            value={field.value}
                                                            onChange={
                                                                field.onChange
                                                            }
                                                            min={debut?.slice(
                                                                0,
                                                                10,
                                                            )}
                                                            max={jour}
                                                            invalid={
                                                                !!errors.periode_fin
                                                            }
                                                        />
                                                    )}
                                                />
                                            </Field>
                                        )}
                                    </>
                                ) : (
                                    <Encadre>
                                        La campagne n’a pas encore ouvert : sa
                                        date de clôture ne peut pas être avancée
                                        avant aujourd’hui. Elle est conservée.
                                    </Encadre>
                                )}
                            </>
                        )}

                        {etape === 1 && campagne && (
                            <>
                                <Lignes
                                    lignes={[
                                        [
                                            "Clôture",
                                            modifierDate
                                                ? `${formatDate(periodeFin)} (avancée)`
                                                : `${formatDate(campagne.periode_fin)} (inchangée)`,
                                        ],
                                    ]}
                                />
                                <Field
                                    id="suspension-motif"
                                    label="Motif de la suspension"
                                    required
                                    error={errors.motif?.message}
                                >
                                    <Textarea
                                        id="suspension-motif"
                                        rows={4}
                                        invalid={!!errors.motif}
                                        placeholder="Ex. Mise à jour des critères, incident technique…"
                                        {...register("motif")}
                                    />
                                </Field>
                                <Encadre ton="warning">
                                    Tant que la campagne est suspendue, la page
                                    de connexion ne propose plus le lien « Faire
                                    une demande d’hébergement ». Vous pourrez la
                                    reprendre depuis la liste des campagnes.
                                </Encadre>
                            </>
                        )}
                    </DialogBody>
                    <DialogFooter className="sm:justify-between">
                        <Button
                            variant="outline"
                            size="sm"
                            className="h-10"
                            onClick={onClose}
                            disabled={isSubmitting}
                        >
                            Annuler
                        </Button>
                        <div className="flex flex-col-reverse gap-2 sm:flex-row">
                            {etape > 0 && (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    className="h-10"
                                    onClick={() => setEtape(0)}
                                    disabled={isSubmitting}
                                >
                                    <ArrowLeft className="size-4" aria-hidden />{" "}
                                    Précédent
                                </Button>
                            )}
                            {etape === 0 ? (
                                <Button
                                    key="suivant"
                                    size="sm"
                                    className="h-10"
                                    onClick={() => void suivant()}
                                >
                                    Suivant{" "}
                                    <ArrowRight
                                        className="size-4"
                                        aria-hidden
                                    />
                                </Button>
                            ) : (
                                <Button
                                    key="envoyer"
                                    type="submit"
                                    size="sm"
                                    className="h-10"
                                    disabled={isSubmitting}
                                >
                                    {isSubmitting ? (
                                        <Loader2
                                            className="size-4 animate-spin"
                                            aria-hidden
                                        />
                                    ) : (
                                        <PauseCircle
                                            className="size-4"
                                            aria-hidden
                                        />
                                    )}
                                    Suspendre la campagne
                                </Button>
                            )}
                        </div>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
