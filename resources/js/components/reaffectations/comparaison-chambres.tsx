import { AlertTriangle, ArrowRight, Check, CircleAlert, RotateCcw, X } from 'lucide-react';
import { useEffect, useState } from 'react';
import { ICON } from '@/components/layout/app-sidebar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { cn } from '@/lib/utils';

/** Conformité des deux chambres d'une demande (App\Services\ComparaisonChambres). */
type Comparaison = {
    /** Chambre de départ puis chambre d'arrivée, avec le résident qui l'occupe. */
    chambres: { numero: string | null; occupant: string | null }[];
    criteres: { libelle: string; valeurs: [string, string]; identique: boolean }[];
    ecarts: number;
    /** Résidents dont le loyer mensuel change. */
    loyers: { resident: string | null; avant: string; apres: string; ecart: string; hausse: boolean }[];
    /** Contrôles d'entrée de chaque résident dans sa nouvelle chambre. */
    controles: { resident: string | null; chambre: string | null; lignes: { critere: string; detail: string; erreur: string | null }[] }[];
    blocages: string[];
    conforme: boolean;
};

/** Comparaison des deux chambres avant la décision du service ; `onConforme` : false si la validation serait refusée. */
export function ComparaisonChambres({ url, chambreId, onConforme }: { url: string; chambreId?: string; onConforme?: (conforme: boolean) => void }) {
    const [donnees, setDonnees] = useState<Comparaison | null>(null);
    const [erreur, setErreur] = useState<string | null>(null);
    const [essai, setEssai] = useState(0);

    useEffect(() => {
        const controleur = new AbortController();
        setDonnees(null);
        setErreur(null);
        onConforme?.(true);

        (async () => {
            try {
                const reponse = await fetch(chambreId ? `${url}?chambre_id=${encodeURIComponent(chambreId)}` : url, {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    signal: controleur.signal,
                });
                const corps = await reponse.json().catch(() => null);
                if (!reponse.ok) throw new Error(corps?.message ?? '');
                setDonnees(corps as Comparaison);
                onConforme?.((corps as Comparaison).conforme);
            } catch (echec) {
                if (controleur.signal.aborted) return;
                const message = echec instanceof Error && !(echec instanceof TypeError) ? echec.message : '';
                setErreur(message || 'La comparaison des chambres n’a pas pu être chargée.');
            }
        })();

        return () => controleur.abort();
        // onConforme : mise à jour d'état du parent, stable.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [url, chambreId, essai]);

    return (
        <section aria-live="polite" aria-busy={!donnees && !erreur} className="space-y-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h3 className="text-sm font-medium text-gray-800">Conformité des deux chambres</h3>
                {donnees && <Verdict donnees={donnees} />}
            </div>

            {erreur && (
                <div className="flex flex-wrap items-center justify-between gap-2 rounded-brand border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                    <span>{erreur}</span>
                    <Button variant="outline" size="sm" onClick={() => setEssai(essai + 1)}>
                        <RotateCcw className="size-4" aria-hidden /> Réessayer
                    </Button>
                </div>
            )}
            {!donnees && !erreur && <Skeleton className="h-40 w-full rounded-brand" />}

            {donnees && (
                <>
                    {donnees.blocages.length > 0 && (
                        <div className="flex gap-2.5 rounded-brand border border-red-200 bg-red-50 p-3 text-sm text-red-800">
                            <CircleAlert {...ICON} className="mt-0.5 shrink-0" aria-hidden />
                            <div className="min-w-0">
                                <p className="font-medium">La demande ne peut pas être validée :</p>
                                <ul className="mt-1 list-disc space-y-0.5 pl-4">
                                    {donnees.blocages.map((blocage) => (
                                        <li key={blocage}>{blocage}</li>
                                    ))}
                                </ul>
                            </div>
                        </div>
                    )}

                    <div className="overflow-hidden rounded-brand border">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Critère</TableHead>
                                    {donnees.chambres.map((chambre, index) => (
                                        <TableHead key={index} className="h-auto py-2 normal-case">
                                            <span className="block text-sm font-medium text-gray-900">Chambre {chambre.numero ?? '—'}</span>
                                            <span className="block text-xs font-normal tracking-normal text-muted">{chambre.occupant ?? 'Nouvelle chambre'}</span>
                                        </TableHead>
                                    ))}
                                    <TableHead>Résultat</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {donnees.criteres.map((critere) => (
                                    <TableRow key={critere.libelle} className={cn(!critere.identique && 'bg-amber-50/60')}>
                                        <TableCell className="py-2 text-muted">{critere.libelle}</TableCell>
                                        {critere.valeurs.map((valeur, index) => (
                                            <TableCell key={index} className={cn('min-w-32 py-2 whitespace-normal', !critere.identique && 'font-medium')}>
                                                {valeur}
                                            </TableCell>
                                        ))}
                                        <TableCell className="py-2">
                                            {critere.identique ? (
                                                <span className="inline-flex items-center gap-1.5 text-xs text-primary">
                                                    <Check className="size-4" aria-hidden /> Identique
                                                </span>
                                            ) : (
                                                <span className="inline-flex items-center gap-1.5 text-xs font-medium text-amber-800">
                                                    <AlertTriangle className="size-4" aria-hidden /> Différent
                                                </span>
                                            )}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>

                    {donnees.loyers.length > 0 && (
                        <div className="rounded-brand border border-amber-200 bg-amber-50 p-3 text-sm text-gray-900">
                            <p className="font-medium text-amber-900">Le loyer mensuel change</p>
                            <ul className="mt-1 space-y-1">
                                {donnees.loyers.map((loyer, index) => (
                                    <li key={index}>
                                        {loyer.resident ?? 'Résident'} : {loyer.avant} → {loyer.apres}{' '}
                                        <span className={cn('font-medium', loyer.hausse ? 'text-red-700' : 'text-primary')}>({loyer.ecart})</span>
                                    </li>
                                ))}
                            </ul>
                            <p className="mt-1 text-xs text-muted">Les loyers déjà enregistrés ne sont pas recalculés automatiquement.</p>
                        </div>
                    )}

                    <div className={cn('grid gap-3', donnees.controles.length > 1 && 'sm:grid-cols-2')}>
                        {donnees.controles.map((controle, index) => (
                            <div key={index} className="min-w-0 rounded-brand border p-3">
                                <p className="flex flex-wrap items-center gap-x-1.5 text-sm font-medium text-gray-900">
                                    {controle.resident ?? 'Résident'}
                                    <ArrowRight className="size-4 text-muted" aria-hidden />
                                    <span className="text-primary">Chambre {controle.chambre ?? '—'}</span>
                                </p>
                                <ul className="mt-2 space-y-1.5">
                                    {controle.lignes.map((ligne) => (
                                        <li key={ligne.critere} className="flex items-start gap-2 text-sm">
                                            {ligne.erreur ? (
                                                <X className="mt-0.5 size-4 shrink-0 text-red-700" aria-label="Non conforme" />
                                            ) : (
                                                <Check className="mt-0.5 size-4 shrink-0 text-primary" aria-label="Conforme" />
                                            )}
                                            <span className="min-w-0">
                                                <span className="text-muted">{ligne.critere} : </span>
                                                <span className={ligne.erreur ? 'font-medium text-red-700' : 'text-gray-900'}>{ligne.detail}</span>
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        ))}
                    </div>
                </>
            )}
        </section>
    );
}

function Verdict({ donnees }: { donnees: Comparaison }) {
    if (!donnees.conforme) return <Badge variant="danger">Non conforme</Badge>;
    if (donnees.ecarts > 0) {
        return (
            <Badge variant="warning">
                Conforme, avec {donnees.ecarts} différence{donnees.ecarts > 1 ? 's' : ''}
            </Badge>
        );
    }

    return <Badge variant="success">Conforme</Badge>;
}
