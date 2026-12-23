import { zodResolver } from '@hookform/resolvers/zod';
import { Circle, CircleCheck, Eye, EyeOff, KeyRound, Loader2 } from 'lucide-react';
import { useMemo, useState, type ComponentProps } from 'react';
import { useForm } from 'react-hook-form';
import { ICON } from '@/components/layout/app-sidebar';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { envoyer } from '@/lib/inertia-form';
import { cn } from '@/lib/utils';
import { motDePasseSchema, reglesActives, type MotDePasse, type ReglesMotDePasse } from '@/schemas/etudiant-profil';

const CHAMPS_MOT_DE_PASSE = ['password', 'password_confirmation'] as const;

type FormulaireMotDePasseProps = {
    regles: ReglesMotDePasse;
    url: string;
    /** Sac d'erreurs nommé de l'action Laravel. */
    errorBag?: string;
};

/** Changement de son propre mot de passe (« Mon profil » admin et étudiant), règles vérifiées en direct. */
export function FormulaireMotDePasse({ regles, url, errorBag }: FormulaireMotDePasseProps) {
    const schema = useMemo(() => motDePasseSchema(regles), [regles]);
    const actives = useMemo(() => reglesActives(regles), [regles]);
    const {
        register,
        handleSubmit,
        setError,
        reset,
        watch,
        formState: { errors, isSubmitting },
    } = useForm<MotDePasse>({ resolver: zodResolver(schema), defaultValues: { password: '', password_confirmation: '' }, mode: 'onTouched' });
    const saisie = watch('password');

    const envoyerMotDePasse = handleSubmit((donnees) =>
        envoyer<MotDePasse>(url, donnees, {
            method: 'put',
            setError,
            champs: CHAMPS_MOT_DE_PASSE,
            errorBag,
            onSuccess: () => reset(),
        }),
    );

    return (
        <form onSubmit={envoyerMotDePasse} noValidate className="flex flex-col gap-4">
            <Field id="password" label="Nouveau mot de passe" required error={errors.password?.message}>
                <ChampMotDePasse id="password" invalid={!!errors.password} describedBy="password-rules" {...register('password')} />
            </Field>
            <ul id="password-rules" className="-mt-2 grid gap-1 text-xs" aria-label="Règles du mot de passe">
                {actives.map((regle) => {
                    const ok = regle.test(saisie);

                    return (
                        <li key={regle.cle} className={cn('flex items-center gap-2', ok ? 'text-primary' : 'text-muted')}>
                            {ok ? <CircleCheck {...ICON} size={14} /> : <Circle {...ICON} size={14} />}
                            {regle.libelle}
                            <span className="sr-only">{ok ? ' : respectée' : ' : non respectée'}</span>
                        </li>
                    );
                })}
            </ul>
            <Field id="password_confirmation" label="Confirmer le nouveau mot de passe" required error={errors.password_confirmation?.message}>
                <ChampMotDePasse id="password_confirmation" invalid={!!errors.password_confirmation} {...register('password_confirmation')} />
            </Field>
            <div className="flex justify-end pt-1">
                <Button type="submit" disabled={isSubmitting} className="w-full font-medium sm:w-auto">
                    {isSubmitting ? <Loader2 {...ICON} className="animate-spin" /> : <KeyRound {...ICON} />}
                    Modifier mon mot de passe
                </Button>
            </div>
        </form>
    );
}

type ChampMotDePasseProps = Omit<ComponentProps<typeof Input>, 'type'> & { describedBy?: string };

/** Champ mot de passe avec bouton afficher / masquer. */
function ChampMotDePasse({ id, invalid, describedBy, ...props }: ChampMotDePasseProps) {
    const [visible, setVisible] = useState(false);
    const decrit = [invalid ? `${id}-error` : null, describedBy].filter(Boolean).join(' ') || undefined;

    return (
        <Input
            id={id}
            type={visible ? 'text' : 'password'}
            autoComplete="new-password"
            invalid={invalid}
            aria-describedby={decrit}
            trailing={
                <button
                    type="button"
                    onClick={() => setVisible((v) => !v)}
                    aria-label={visible ? 'Masquer le mot de passe' : 'Afficher le mot de passe'}
                    aria-pressed={visible}
                    className="grid size-9 cursor-pointer place-items-center rounded-brand text-muted hover:bg-soft hover:text-primary focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none"
                >
                    {visible ? <EyeOff {...ICON} /> : <Eye {...ICON} />}
                </button>
            }
            {...props}
        />
    );
}
