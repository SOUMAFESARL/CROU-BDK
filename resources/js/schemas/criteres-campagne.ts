import { z } from "zod";
import {
    CODES_MERITE,
    DEPARTAGE_VOLET,
    MERITE_ADMISSION,
    placesCasSociaux,
    type CritereDepartage,
    type CleSeuilMerite,
    type MeriteRegle,
    type PlacesCite,
    type Regles,
    type ReglesGenerales,
    type NiveauEtudeOption,
    type Volet,
} from "@/components/campagnes/criteres";

/**
 * Assistants des critères d'une campagne : paramétrage général et critères d'un volet (admission ou réadmission).
 * Mêmes bornes que `CampagneCriteresRequest` (Laravel reste la source de vérité). Les nombres sont saisis en texte
 * et convertis à l'envoi. Le bloc du volet (`readmission` ou `admission`) est présent et validé ; l'autre reste absent.
 */

const capitaliser = (texte: string) =>
    texte.charAt(0).toUpperCase() + texte.slice(1);

/** Nombre saisi en texte, borné ; `requis: false` accepte le champ vide, `decimal` accepte deux décimales. */
const nombreBorne = (
    label: string,
    min: number,
    max: number,
    { requis = true, decimal = false } = {},
) =>
    z
        .string()
        .trim()
        .superRefine((valeur, ctx) => {
            if (valeur === "") {
                if (requis)
                    ctx.addIssue({
                        code: "custom",
                        message: `Renseignez ${label}.`,
                    });
                return;
            }
            const n = Number(valeur.replace(",", "."));
            if (
                Number.isNaN(n) ||
                (decimal ? !/^\d+([.,]\d{1,2})?$/.test(valeur) : !Number.isInteger(n))
            )
                ctx.addIssue({
                    code: "custom",
                    message: decimal
                        ? `${capitaliser(label)} doit être un nombre (deux décimales au plus).`
                        : `${capitaliser(label)} doit être un nombre entier.`,
                });
            else if (n < min || n > max)
                ctx.addIssue({
                    code: "custom",
                    message: `${capitaliser(label)} doit être compris entre ${min} et ${max}.`,
                });
        });

const entier = (label: string, min: number, max: number, requis = true) =>
    nombreBorne(label, min, max, { requis });

const texte = (valeur: number | null | undefined) =>
    valeur === null || valeur === undefined ? "" : String(valeur);
const nombre = (valeur: string) =>
    valeur.trim() === "" ? null : Number(valeur.replace(",", "."));

/* ------------------------------------------------------------------ */
/* Paramétrage général                                                 */
/* ------------------------------------------------------------------ */

export const generalSchema = z.object({
    rang_filiere: z.object({
        actif: z.boolean(),
        n: entier("le nombre de premiers par filière", 1, 100),
        groupe: z.enum(["filiere_niveau", "filiere"]),
    }),
    clubs: z.object({
        actif: z.boolean(),
        n: entier("le nombre de premiers des clubs", 1, 100),
    }),
    cas_sociaux: z.object({
        actif: z.boolean(),
        taux: entier("la part des cas sociaux", 0, 100),
        base: z.enum(["places_readmission_cite", "capacite_cite"]),
    }),
    comite: z.object({
        actif: z.boolean(),
        places: entier("le nombre de places du comité", 0, 100000),
    }),
    age_max: z.array(
        z.object({
            niveau: z.string(),
            age: entier("l’âge maximum", 15, 60, false),
        }),
    ),
    priorite_boursiers: z.boolean(),
    appliquer: z.boolean(),
});

export type GeneralFormInput = z.input<typeof generalSchema>;
export type GeneralFormOutput = z.output<typeof generalSchema>;

/** Valeurs initiales du paramétrage général ; un champ d'âge par niveau d'études (vide = pas de limite). */
export function valeursGenerales(
    regles: ReglesGenerales,
    niveaux: NiveauEtudeOption[],
    appliquer: boolean,
): GeneralFormInput {
    const ages = new Map(regles.age_max.map((ligne) => [ligne.niveau, ligne.age]));
    // Niveaux du paramétrage, puis ceux d'un âge enregistré pour un niveau supprimé depuis.
    const codes = [
        ...niveaux.map((niveau) => niveau.value),
        ...regles.age_max
            .map((ligne) => ligne.niveau)
            .filter((code) => !niveaux.some((niveau) => niveau.value === code)),
    ];

    return {
        rang_filiere: {
            actif: regles.rang_filiere.actif,
            n: texte(regles.rang_filiere.n),
            groupe: regles.rang_filiere.groupe,
        },
        clubs: { actif: regles.clubs.actif, n: texte(regles.clubs.n) },
        cas_sociaux: {
            actif: regles.cas_sociaux.actif,
            taux: texte(regles.cas_sociaux.taux),
            base: regles.cas_sociaux.base,
        },
        comite: {
            actif: regles.comite.actif,
            places: texte(regles.comite.places),
        },
        age_max: codes.map((code) => ({ niveau: code, age: texte(ages.get(code)) })),
        // Cochée par défaut (modèle CROU).
        priorite_boursiers: regles.priorite_boursiers ?? true,
        appliquer,
    };
}

/** Paramétrage général saisi → format attendu par le serveur. */
export function generalAEnvoyer(v: GeneralFormOutput) {
    const n = (valeur: string) => Number(valeur);
    return {
        rang_filiere: {
            actif: v.rang_filiere.actif,
            n: n(v.rang_filiere.n),
            groupe: v.rang_filiere.groupe,
        },
        clubs: { actif: v.clubs.actif, n: n(v.clubs.n) },
        cas_sociaux: {
            actif: v.cas_sociaux.actif,
            taux: n(v.cas_sociaux.taux),
            base: v.cas_sociaux.base,
        },
        comite: { actif: v.comite.actif, places: n(v.comite.places) },
        age_max: v.age_max
            .filter((ligne) => ligne.age.trim() !== "")
            .map((ligne) => ({ niveau: ligne.niveau, age: n(ligne.age) })),
        priorite_boursiers: v.priorite_boursiers,
    };
}

/* ------------------------------------------------------------------ */
/* Critères d'un volet                                                 */
/* ------------------------------------------------------------------ */

const placesCite = z.object({
    cite_id: z.string(),
    places: entier("le nombre de places", 0, 100000, false),
});

const blocReadmission = z.object({
    loyers: z.object({
        actif: z.boolean(),
        mois_exiges: entier("le nombre de mois exigés", 1, 12),
    }),
    // Crédits exigés : pourcentage pour toutes les filières, seuil propre à une filière (école sur concours : C1).
    credits: z.object({
        actif: z.boolean(),
        seuil_defaut: entier("le pourcentage de crédits exigé", 0, 100),
        filieres: z.array(
            z.object({
                filiere_id: z.string().min(1, "Choisissez la filière."),
                seuil: entier("le pourcentage de la filière", 0, 100),
                concours: z.boolean(),
            }),
        ),
    }),
    conduite_actif: z.boolean(),
    /** Bornée par la note initiale du paramétrage des sanctions : contrôlée dans `reglesCroisees`. */
    conduite_note_min: z.string(),
    age_actif: z.boolean(),
    report_places: z.enum(["C6_puis_admission", "C6", "admission", "vacant"]),
});

/** Un mérite d'admission ; les seuils sont bornés selon le mérite dans `superRefine`. */
const meriteAdmission = z.object({
    actif: z.boolean(),
    seuil: z.string(),
});

/** Note du bac : un seuil par type de bac (`seuil` : enseignement général, `seuil_technique` : enseignement technique). */
const meriteBac = meriteAdmission.extend({ seuil_technique: z.string() });

/** Seuil saisi d'un mérite (texte), quel que soit le mérite. */
const seuilSaisi = (m: { seuil: string; seuil_technique?: string }, cle: CleSeuilMerite) => m[cle] ?? "";

const blocAdmission = z.object({
    merite: z
        .object({
            moyenne_bac_desc: meriteBac,
            credits_desc: meriteAdmission,
        })
        .refine(
            (merite) => CODES_MERITE.some((code) => merite[code].actif),
            "Retenez au moins un critère de mérite.",
        ),
    ville_bac: z
        .string()
        .trim()
        .min(1, "Renseignez la ville de référence.")
        .max(100, "100 caractères au maximum."),
});

export const criteresSchema = z
    .object({
        calendrier: z.object({
            date_liste_provisoire: z.string(),
            delai_completude_jours: entier("le délai de complétude", 0, 60),
        }),
        recevabilite: z.object({ internationaux: z.boolean() }),
        // Caution et avance exigées à l'entrée, en mois de loyer (mêmes bornes que `CriteresCampagne::MOIS_CONDITIONS_MAX`).
        conditions: z.object({
            caution_mois: entier("le nombre de mois de caution", 0, 24),
            avance_mois: entier("le nombre de mois d’avance", 0, 24),
        }),
        readmission: blocReadmission.optional(),
        admission: blocAdmission.optional(),
        classement: z.object({
            // Critères du volet, dans l'ordre ; un critère décoché est désactivé (au moins un reste actif).
            departage: z
                .array(
                    z.object({
                        critere: z.enum([
                            "age_plus_jeune",
                            "excellence",
                            "comportement",
                            "hors_ville_bac",
                        ]),
                        actif: z.boolean(),
                    }),
                )
                .min(1)
                .refine(
                    (liste) => liste.some((item) => item.actif),
                    "Gardez au moins un critère de départage actif.",
                ),
            k_liste_elargie: entier("le coefficient de la liste élargie", 1, 5),
        }),
        places: z.array(placesCite),
        appliquer: z.boolean(),
    })
    .superRefine((v, ctx) => {
        // Seuils de rejet en admission : bornés selon le mérite (note du bac sur 400 en enseignement général et sur 480 en
        // enseignement technique, crédits sur 60), exigés quand le mérite est retenu.
        const a = v.admission;
        if (!a) return;
        CODES_MERITE.forEach((code) => {
            const m = a.merite[code];
            if (!m.actif) return;
            MERITE_ADMISSION[code].seuils.forEach((s) => {
                const resultat = nombreBorne(s.label.toLowerCase(), 0, s.max, {
                    decimal: true,
                }).safeParse(seuilSaisi(m, s.cle));
                if (!resultat.success)
                    ctx.addIssue({
                        code: "custom",
                        path: ["admission", "merite", code, s.cle],
                        message:
                            resultat.error.issues[0]?.message ?? "Seuil invalide.",
                    });
            });
        });
    });

export type CriteresFormInput = z.input<typeof criteresSchema>;
export type CriteresFormOutput = z.output<typeof criteresSchema>;

const meriteSaisi = (m: MeriteRegle) => ({
    actif: m.actif,
    seuil: texte(m.seuil),
});

/** Valeurs initiales de l'assistant à partir des critères et des places enregistrés du volet. */
export function valeursInitiales(
    volet: Volet,
    regles: Regles,
    places: PlacesCite[],
    appliquer: boolean,
): CriteresFormInput {
    const { readmission: r, admission: a, classement: c } = regles;
    const criteresVolet = DEPARTAGE_VOLET[volet];

    return {
        calendrier: {
            date_liste_provisoire:
                regles.calendrier.date_liste_provisoire ?? "",
            delai_completude_jours: texte(
                regles.calendrier.delai_completude_jours,
            ),
        },
        recevabilite: { internationaux: regles.recevabilite.internationaux },
        conditions: {
            caution_mois: texte(regles.conditions?.caution_mois),
            avance_mois: texte(regles.conditions?.avance_mois),
        },
        readmission:
            volet === "readmission" && r
                ? {
                      loyers: {
                          actif: r.loyers.actif,
                          mois_exiges: texte(r.loyers.mois_exiges),
                      },
                      credits: {
                          actif: r.credits.actif,
                          seuil_defaut: texte(r.credits.seuil_defaut),
                          filieres: r.credits.filieres.map((ligne) => ({
                              filiere_id: ligne.filiere_id,
                              seuil: texte(ligne.seuil),
                              concours: ligne.concours,
                          })),
                      },
                      conduite_actif: r.conduite.actif,
                      conduite_note_min: texte(r.conduite.note_min),
                      age_actif: r.age_actif,
                      report_places: r.report_places,
                  }
                : undefined,
        admission:
            volet === "admission" && a
                ? {
                      merite: {
                          moyenne_bac_desc: {
                              ...meriteSaisi(a.merite.moyenne_bac_desc),
                              seuil_technique: texte(a.merite.moyenne_bac_desc.seuil_technique),
                          },
                          credits_desc: meriteSaisi(a.merite.credits_desc),
                      },
                      ville_bac: a.ville_bac,
                  }
                : undefined,
        classement: {
            // Actifs dans l'ordre enregistré, puis les critères du volet désactivés.
            departage: [
                ...c.departage
                    .filter((critere) => criteresVolet.includes(critere))
                    .map((critere) => ({ critere, actif: true })),
                ...criteresVolet
                    .filter((critere) => !c.departage.includes(critere))
                    .map((critere: CritereDepartage) => ({
                        critere,
                        actif: false,
                    })),
            ],
            k_liste_elargie: texte(c.k_liste_elargie),
        },
        places: places.map((ligne) => ({
            cite_id: ligne.cite_id,
            places: texte(ligne.places),
        })),
        appliquer,
    };
}

/** Critères saisis → format attendu par le serveur pour le volet. */
export function reglesAEnvoyer(volet: Volet, v: CriteresFormOutput) {
    const n = (valeur: string) => Number(valeur);
    const commun = {
        recevabilite: { internationaux: v.recevabilite.internationaux },
        conditions: {
            caution_mois: n(v.conditions.caution_mois),
            avance_mois: n(v.conditions.avance_mois),
        },
    };
    const classement = {
        departage: v.classement.departage
            .filter((item) => item.actif)
            .map((item) => item.critere),
        k_liste_elargie: n(v.classement.k_liste_elargie),
    };

    if (volet === "admission" && v.admission) {
        const a = v.admission;
        return {
            ...commun,
            calendrier: {
                date_liste_provisoire:
                    v.calendrier.date_liste_provisoire || null,
                delai_completude_jours: n(v.calendrier.delai_completude_jours),
            },
            admission: {
                merite: Object.fromEntries(
                    CODES_MERITE.map((code) => [
                        code,
                        {
                            actif: a.merite[code].actif,
                            ...Object.fromEntries(
                                MERITE_ADMISSION[code].seuils.map((s) => [
                                    s.cle,
                                    nombre(seuilSaisi(a.merite[code], s.cle)),
                                ]),
                            ),
                        },
                    ]),
                ),
                ville_bac: a.ville_bac,
            },
            classement,
        };
    }

    const r = v.readmission!;
    return {
        ...commun,
        calendrier: {
            date_liste_provisoire: v.calendrier.date_liste_provisoire || null,
            delai_completude_jours: n(v.calendrier.delai_completude_jours),
        },
        readmission: {
            loyers: {
                actif: r.loyers.actif,
                mois_exiges: n(r.loyers.mois_exiges),
            },
            credits: {
                actif: r.credits.actif,
                seuil_defaut: n(r.credits.seuil_defaut),
                filieres: r.credits.filieres.map((ligne) => ({
                    filiere_id: ligne.filiere_id,
                    seuil: n(ligne.seuil),
                    concours: ligne.concours,
                })),
            },
            conduite: {
                actif: r.conduite_actif,
                note_min: nombre(r.conduite_note_min),
            },
            age_actif: r.age_actif,
            report_places: r.report_places,
        },
        classement,
    };
}

/** Places saisies → format attendu par le serveur. */
export function placesAEnvoyer(v: CriteresFormOutput) {
    return v.places.map((ligne) => ({
        cite_id: ligne.cite_id,
        places: nombre(ligne.places),
    }));
}

/** Places réservées en réadmission (cas sociaux calculés par cité + comité) pour les places saisies. */
export function reservationsSaisies(
    v: CriteresFormInput,
    general: ReglesGenerales | null,
    capacites: Record<string, { capacite: number }>,
) {
    const saisies = v.places.filter((ligne) => ligne.places.trim() !== "");
    const total = saisies.reduce((s, l) => s + (nombre(l.places) ?? 0), 0);
    if (!general) return { total, casSociaux: 0, comite: 0, saisies: saisies.length };
    const casSociaux = saisies.reduce(
        (s, l) =>
            s +
            (placesCasSociaux(general.cas_sociaux, {
                capacite: capacites[l.cite_id]?.capacite ?? 0,
                places: nombre(l.places),
            }) ?? 0),
        0,
    );
    const comite = general.comite.actif ? general.comite.places : 0;
    return { total, casSociaux, comite, saisies: saisies.length };
}

type Contexte = {
    volet: Volet;
    capacites: Record<
        string,
        { cite: string; capacite: number; autre: number | null }
    >;
    cloture: string | null;
    controlerPlaces: boolean;
    controlerRegles: boolean;
    general: ReglesGenerales | null;
    /** Note de conduite initiale (réadmission) : maximum de la note minimale exigée. */
    noteConduite?: number | null;
};

/**
 * Règles entre champs (mêmes contrôles que le service) : dates après la clôture, une filière au plus une fois dans les
 * crédits de réadmission, places du volet + places de l'autre volet ≤ capacité, places réservées en réadmission
 * (cas sociaux + comité) ≤ places de réadmission. Clé = chemin du champ.
 */
export function reglesCroisees(
    v: CriteresFormInput,
    ctx: Contexte,
): Record<string, string> {
    const erreurs: Record<string, string> = {};
    const jjmmaaaa = (iso: string) => iso.split("-").reverse().join("/");

    if (ctx.controlerRegles) {
        const liste = v.calendrier.date_liste_provisoire;
        if (ctx.cloture && liste && liste < ctx.cloture) {
            erreurs["calendrier.date_liste_provisoire"] =
                `La liste provisoire ne peut pas précéder la clôture des dépôts (${jjmmaaaa(ctx.cloture)}).`;
        }
        const r = v.readmission;
        if (ctx.volet === "readmission" && r) {
            const vues = new Set<string>();
            r.credits.filieres.forEach((ligne, index) => {
                if (ligne.filiere_id && vues.has(ligne.filiere_id))
                    erreurs[`readmission.credits.filieres.${index}.filiere_id`] =
                        "Cette filière a déjà son propre seuil.";
                vues.add(ligne.filiere_id);
            });
        }
        if (ctx.volet === "readmission" && r?.conduite_actif) {
            const resultat = nombreBorne(
                "la note de conduite minimale",
                0,
                ctx.noteConduite ?? 100,
                { decimal: true },
            ).safeParse(r.conduite_note_min);
            if (!resultat.success)
                erreurs["readmission.conduite_note_min"] =
                    resultat.error.issues[0]?.message ?? "Note invalide.";
        }
        if (
            new Set(v.classement.departage.map((item) => item.critere)).size !==
            v.classement.departage.length
        ) {
            erreurs["classement.departage"] =
                "Chaque critère de départage ne doit apparaître qu’une fois.";
        }
    }

    if (ctx.controlerPlaces || ctx.controlerRegles) {
        v.places.forEach((ligne, index) => {
            const info = ctx.capacites[ligne.cite_id];
            if (!info) return;
            const places = nombre(ligne.places);
            const total = (places ?? 0) + (info.autre ?? 0);
            if (total > info.capacite) {
                erreurs[`places.${index}.places`] = info.autre
                    ? `${places ?? 0} places + ${info.autre} réservées à l’autre volet pour une capacité de ${info.capacite}.`
                    : `${places ?? 0} places pour une capacité de ${info.capacite}.`;
            }
        });
        if (ctx.volet === "readmission" && v.places.length > 0) {
            const r = reservationsSaisies(v, ctx.general, ctx.capacites);
            if (r.saisies > 0 && r.casSociaux + r.comite > r.total) {
                erreurs["places.0.places"] ??=
                    `Les places réservées (cas sociaux : ${r.casSociaux}, comité : ${r.comite}) dépassent les ${r.total} places de réadmission.`;
            }
        }
    }

    return erreurs;
}
