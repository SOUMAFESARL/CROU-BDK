import { Link, router, usePage } from '@inertiajs/react';
import { zodResolver } from '@hookform/resolvers/zod';
import { Building2, CircleAlert, Eye, EyeOff, Globe, Loader2, Lock, Mail, RotateCcw, Save, User, WandSparkles, X } from 'lucide-react';
import { type ReactNode, useEffect, useMemo, useState } from 'react';
import { ICON } from '@/components/layout/app-sidebar';
import { Controller, useForm } from 'react-hook-form';
import { toast } from 'sonner';
import { z } from 'zod';
import { Button, buttonVariants } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { formatTelephone } from '@/lib/telephone';
import { cn } from '@/lib/utils';
import type { SharedProps } from '@/types/global';

export type Option = { id: string; name: string };

/** Libellé d'une cité encore autorisée à l'utilisateur mais supprimée depuis. */
const CITE_INDISPONIBLE = 'Cité indisponible';

export type PasswordPolicy = {
    min: number;
    mixedCase: boolean;
    numbers: boolean;
    symbols: boolean;
};

export type UserFormValues = {
    genre_id: string;
    name: string;
    telephone_principal: string;
    email: string;
    role_id: string;
    acces_cites: string[];
    password: string;
};

type UserFormProps = {
    /** « edit » : mot de passe facultatif (vide = inchangé) et envoi en PUT. */
    mode: 'create' | 'edit';
    genres: Option[];
    roles: Option[];
    cites?: Option[];
    canAssignRole: boolean;
    telephonePrefixes: string[];
    passwordPolicy: PasswordPolicy;
    submitUrl: string;
    cancelUrl: string;
    initialValues?: Partial<UserFormValues>;
};

const FIELDS = ['genre_id', 'name', 'telephone_principal', 'email', 'role_id', 'acces_cites', 'password'] as const;

const passwordRules = (policy: PasswordPolicy) =>
    z
        .string()
        .min(policy.min, `Le mot de passe doit contenir au moins ${policy.min} caractères.`)
        .refine((value) => !policy.mixedCase || (/[a-z]/.test(value) && /[A-Z]/.test(value)), 'Le mot de passe doit contenir une majuscule et une minuscule.')
        .refine((value) => !policy.numbers || /\d/.test(value), 'Le mot de passe doit contenir au moins un chiffre.')
        .refine((value) => !policy.symbols || /[^A-Za-z0-9]/.test(value), 'Le mot de passe doit contenir au moins un caractère spécial.');

const buildSchema = (prefixes: string[], policy: PasswordPolicy, passwordRequired: boolean) =>
    z.object({
        genre_id: z.string().min(1, 'La civilité est obligatoire.'),
        name: z.string().trim().min(1, 'Le nom est obligatoire.').max(255, 'Le nom ne doit pas dépasser 255 caractères.'),
        telephone_principal: z
            .string()
            .transform((value) => value.replace(/\D/g, ''))
            .pipe(
                z
                    .string()
                    .min(1, 'Le téléphone principal est obligatoire.')
                    .length(10, 'Le téléphone doit contenir exactement 10 chiffres.')
                    .refine(
                        (digits) => prefixes.includes(digits.slice(0, 2)),
                        `Le téléphone doit être un numéro ivoirien commençant par ${prefixes.join(', ')}.`,
                    ),
            ),
        email: z.string().trim().min(1, "L'adresse email est obligatoire.").pipe(z.email("L'adresse email n'est pas valide.")),
        role_id: z.string().min(1, 'Le rôle est obligatoire.'),
        acces_cites: z.array(z.string()),
        password: passwordRequired
            ? z.string().min(1, 'Le mot de passe est obligatoire.').pipe(passwordRules(policy))
            : z.union([z.literal(''), passwordRules(policy)]),
    });

type FormInput = z.input<ReturnType<typeof buildSchema>>;
type FormOutput = z.output<ReturnType<typeof buildSchema>>;

const DEFAULTS: FormInput = { genre_id: '', name: '', telephone_principal: '', email: '', role_id: '', acces_cites: [], password: '' };

const MINUSCULES = 'abcdefghijkmnpqrstuvwxyz';
const MAJUSCULES = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
const CHIFFRES = '23456789';
const SYMBOLES = '!@#$%&*?-_+=';

/** Entier aléatoire dans [0, max[ tiré de l'aléa cryptographique du navigateur. */
const hasard = (max: number) => crypto.getRandomValues(new Uint32Array(1))[0] % max;

/**
 * Mot de passe aléatoire respectant la politique (longueur, majuscule/minuscule, chiffre, caractère spécial) :
 * au moins 12 caractères, un caractère de chaque famille exigée, puis mélange. Caractères ambigus (l, I, O, 0, 1) exclus.
 */
function genererMotDePasse(policy: PasswordPolicy): string {
    const familles = [MINUSCULES, ...(policy.mixedCase ? [MAJUSCULES] : []), ...(policy.numbers ? [CHIFFRES] : []), ...(policy.symbols ? [SYMBOLES] : [])];
    const tous = familles.join('') + (policy.mixedCase ? '' : MAJUSCULES) + (policy.numbers ? '' : CHIFFRES);
    const longueur = Math.max(policy.min, 12);
    const caracteres = familles.map((famille) => famille[hasard(famille.length)]);
    while (caracteres.length < longueur) {
        caracteres.push(tous[hasard(tous.length)]);
    }
    for (let i = caracteres.length - 1; i > 0; i--) {
        const j = hasard(i + 1);
        [caracteres[i], caracteres[j]] = [caracteres[j], caracteres[i]];
    }

    return caracteres.join('');
}

function passwordHint(policy: PasswordPolicy, optional: boolean) {
    const rules = [`${policy.min} caractères minimum`];
    if (policy.mixedCase) rules.push('une majuscule et une minuscule');
    if (policy.numbers) rules.push('un chiffre');
    if (policy.symbols) rules.push('un caractère spécial');
    const hint = `${rules.join(', ')}.`;
    return optional ? `Laissez vide pour conserver le mot de passe actuel. Sinon : ${hint}` : hint;
}

export function UserForm({ mode, genres, roles, cites = [], canAssignRole, telephonePrefixes, passwordPolicy, submitUrl, cancelUrl, initialValues }: UserFormProps) {
    const { errors: serverErrors } = usePage<SharedProps>().props;
    const [showPassword, setShowPassword] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const isEdit = mode === 'edit';

    const defaultValues = useMemo<FormInput>(
        () => ({
            ...DEFAULTS,
            ...initialValues,
            telephone_principal: formatTelephone(initialValues?.telephone_principal),
            password: '',
        }),
        [initialValues],
    );
    const schema = useMemo(() => buildSchema(telephonePrefixes, passwordPolicy, !isEdit), [telephonePrefixes, passwordPolicy, isEdit]);
    const {
        register,
        control,
        handleSubmit,
        setError,
        setValue,
        reset,
        formState: { errors, isDirty },
    } = useForm<FormInput, unknown, FormOutput>({
        resolver: zodResolver(schema),
        mode: 'onTouched',
        defaultValues,
    });

    // Erreurs renvoyées par la validation Laravel (UserRequest), ex. e-mail déjà utilisé.
    useEffect(() => {
        FIELDS.forEach((field) => {
            if (serverErrors[field]) setError(field, { message: serverErrors[field] });
        });
    }, [serverErrors, setError]);

    const onSubmit = (values: FormOutput) => {
        const options = {
            preserveScroll: true,
            onStart: () => setSubmitting(true),
            onFinish: () => setSubmitting(false),
        };
        if (isEdit) {
            const { acces_cites, ...profile } = values;
            const unchanged = acces_cites.length === defaultValues.acces_cites.length
                && acces_cites.every((id) => defaultValues.acces_cites.includes(id));
            const unavailable = acces_cites.some((id) => !cites.some((cite) => cite.id === id));
            router.put(submitUrl, unchanged && unavailable ? profile : values, options);
        } else {
            router.post(submitUrl, values, options);
        }
    };

    const describedBy = (field: (typeof FIELDS)[number], withHint = false) =>
        errors[field] ? `${field}-error` : withHint ? `${field}-hint` : undefined;

    const citeError = errors.acces_cites?.message ?? Object.entries(serverErrors).find(([key]) => key.startsWith('acces_cites.'))?.[1];
    const unknownErrors = Object.entries(serverErrors).filter(([key]) => !(FIELDS as readonly string[]).includes(key) && !key.startsWith('acces_cites.'));
    const citeOptions = [
        ...cites,
        ...(initialValues?.acces_cites ?? [])
            .filter((id) => !cites.some((cite) => cite.id === id))
            .map((id) => ({ id, name: CITE_INDISPONIBLE })),
    ];
    // Création : attribuer un rôle est obligatoire. Édition : le rôle actuel peut être conservé sans ce droit.
    const blocked = !canAssignRole && !isEdit;

    /** Création : remplit le champ avec un mot de passe conforme, l'affiche et le copie pour le transmettre à l'utilisateur. */
    const generer = () => {
        const motDePasse = genererMotDePasse(passwordPolicy);
        setValue('password', motDePasse, { shouldDirty: true, shouldValidate: true });
        setShowPassword(true);
        // Presse-papiers indisponible hors HTTPS / localhost : le mot de passe reste visible dans le champ.
        if (!navigator.clipboard) {
            toast.success('Mot de passe généré.');
            return;
        }
        navigator.clipboard.writeText(motDePasse).then(
            () => toast.success('Mot de passe généré et copié dans le presse-papiers.'),
            () => toast.success('Mot de passe généré.'),
        );
    };

    return (
        <form onSubmit={handleSubmit(onSubmit)} noValidate className="rounded-brand border bg-white">
            <div className="space-y-6 p-4 md:p-6">
                {!canAssignRole && (
                    <p role="alert" className="flex items-center gap-2 rounded-brand border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                        <CircleAlert className="size-4 shrink-0" aria-hidden />
                        {isEdit
                            ? "Vous n'avez pas le droit d'attribuer un rôle : le rôle actuel sera conservé."
                            : "Vous n'avez pas le droit d'attribuer un rôle : la création d'un compte vous est donc impossible."}
                    </p>
                )}
                {unknownErrors.length > 0 && (
                    <p role="alert" className="flex items-center gap-2 rounded-brand border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                        <CircleAlert className="size-4 shrink-0" aria-hidden />
                        {unknownErrors[0][1]}
                    </p>
                )}

                <div className="grid grid-cols-1 gap-x-6 gap-y-5 lg:grid-cols-2">
                    <Field id="genre_id" label="Civilité" required error={errors.genre_id?.message}>
                        <Controller
                            control={control}
                            name="genre_id"
                            render={({ field }) => (
                                <Select name={field.name} value={field.value} onValueChange={field.onChange} onOpenChange={(open) => !open && field.onBlur()}>
                                    <SelectTrigger id="genre_id" ref={field.ref} invalid={!!errors.genre_id} aria-describedby={describedBy('genre_id')}>
                                        <SelectValue placeholder="Sélectionnez une civilité" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {genres.map((genre) => (
                                            <SelectItem key={genre.id} value={genre.id}>
                                                {genre.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            )}
                        />
                    </Field>

                    <Field id="name" label="Nom complet" required error={errors.name?.message}>
                        <Input
                            id="name"
                            autoComplete="name"
                            placeholder="Ex : Kouassi Jean"
                            icon={<User />}
                            invalid={!!errors.name}
                            aria-describedby={describedBy('name')}
                            {...register('name')}
                        />
                    </Field>

                    <Field id="telephone_principal" label="Téléphone" required error={errors.telephone_principal?.message}>
                        <Controller
                            control={control}
                            name="telephone_principal"
                            render={({ field }) => (
                                <Input
                                    id="telephone_principal"
                                    ref={field.ref}
                                    name={field.name}
                                    value={field.value}
                                    onBlur={field.onBlur}
                                    onChange={(event) => field.onChange(formatTelephone(event.target.value))}
                                    type="tel"
                                    inputMode="numeric"
                                    autoComplete="tel-national"
                                    maxLength={14}
                                    placeholder="07 00 00 00 00"
                                    icon={<span className="text-sm font-medium text-gray-700">+225</span>}
                                    className="pl-14 tracking-wide tabular-nums"
                                    invalid={!!errors.telephone_principal}
                                    aria-describedby={describedBy('telephone_principal')}
                                />
                            )}
                        />
                    </Field>

                    <Field id="email" label="Adresse e-mail" required error={errors.email?.message}>
                        <Input
                            id="email"
                            type="email"
                            autoComplete="email"
                            placeholder="Ex : jean.kouassi@exemple.ci"
                            icon={<Mail />}
                            invalid={!!errors.email}
                            aria-describedby={describedBy('email')}
                            {...register('email')}
                        />
                    </Field>

                    <Field id="role_id" label="Rôle" required error={errors.role_id?.message}>
                        <Controller
                            control={control}
                            name="role_id"
                            render={({ field }) => (
                                <Select
                                    name={field.name}
                                    value={field.value}
                                    onValueChange={field.onChange}
                                    onOpenChange={(open) => !open && field.onBlur()}
                                    disabled={!canAssignRole}
                                >
                                    <SelectTrigger id="role_id" ref={field.ref} invalid={!!errors.role_id} aria-describedby={describedBy('role_id')}>
                                        <SelectValue placeholder="Sélectionnez un rôle" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {roles.map((role) => (
                                            <SelectItem key={role.id} value={role.id}>
                                                {role.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            )}
                        />
                    </Field>

                    <Field
                        id="password"
                        label={isEdit ? 'Nouveau mot de passe' : 'Mot de passe'}
                        required={!isEdit}
                        error={errors.password?.message}
                        hint={passwordHint(passwordPolicy, isEdit)}
                    >
                        <Input
                            id="password"
                            type={showPassword ? 'text' : 'password'}
                            autoComplete="new-password"
                            icon={<Lock />}
                            invalid={!!errors.password}
                            aria-describedby={describedBy('password', true)}
                            className={isEdit ? undefined : 'pr-20'}
                            trailing={
                                <span className="flex items-center">
                                    {!isEdit && (
                                        <button
                                            type="button"
                                            onClick={generer}
                                            disabled={submitting}
                                            aria-label="Générer un mot de passe"
                                            title="Générer un mot de passe"
                                            className="inline-flex size-9 cursor-pointer items-center justify-center rounded-brand text-muted transition-colors hover:bg-soft hover:text-primary focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-60"
                                        >
                                            <WandSparkles className="size-4" aria-hidden />
                                        </button>
                                    )}
                                    <button
                                        type="button"
                                        onClick={() => setShowPassword((value) => !value)}
                                        aria-label={showPassword ? 'Masquer le mot de passe' : 'Afficher le mot de passe'}
                                        className="inline-flex size-9 cursor-pointer items-center justify-center rounded-brand text-muted transition-colors hover:bg-soft hover:text-primary focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none"
                                    >
                                        {showPassword ? <EyeOff className="size-4" aria-hidden /> : <Eye className="size-4" aria-hidden />}
                                    </button>
                                </span>
                            }
                            {...register('password')}
                        />
                    </Field>

                    <Controller
                        control={control}
                        name="acces_cites"
                        render={({ field }) => (
                            <AccesCites
                                value={field.value}
                                onChange={field.onChange}
                                options={citeOptions}
                                error={citeError}
                                disabled={submitting}
                            />
                        )}
                    />
                </div>
            </div>

            <div className="flex flex-col-reverse gap-2 border-t px-4 py-4 sm:flex-row sm:justify-end md:px-6">
                <Link href={cancelUrl} className={cn(buttonVariants({ variant: 'outline' }), 'h-10')}>
                    <X className="size-4" aria-hidden />
                    Annuler
                </Link>
                {isEdit && (
                    <Button type="button" variant="outline" className="h-10" disabled={!isDirty || submitting} onClick={() => reset(defaultValues)}>
                        <RotateCcw className="size-4" aria-hidden />
                        Réinitialiser
                    </Button>
                )}
                <Button type="submit" className="h-10" disabled={submitting || blocked}>
                    {submitting ? <Loader2 className="size-4 animate-spin" aria-hidden /> : <Save className="size-4" aria-hidden />}
                    {submitting ? 'Enregistrement…' : isEdit ? 'Enregistrer les modifications' : 'Enregistrer'}
                </Button>
            </div>
        </form>
    );
}

/**
 * Accès aux cités : « Toutes les cités » (liste vide = aucune restriction) ou une sélection de cités.
 * Cartes de choix aux couleurs de la charte (même rendu que `ChoixCarte`), sur toute la largeur du formulaire.
 */
function AccesCites({
    value,
    onChange,
    options,
    error,
    disabled,
}: {
    value: string[];
    onChange: (value: string[]) => void;
    options: Option[];
    error?: string;
    disabled: boolean;
}) {
    const global = value.length === 0;
    const basculer = (id: string, coche: boolean) => onChange(coche ? [...value, id] : value.filter((item) => item !== id));

    return (
        <fieldset className="space-y-2 lg:col-span-2" aria-describedby={error ? 'acces_cites-error' : 'acces_cites-hint'}>
            <div className="flex flex-wrap items-center justify-between gap-2">
                <legend className="text-sm font-medium text-gray-800">Accès aux cités</legend>
                <span
                    className={cn(
                        'inline-flex items-center gap-1.5 rounded-sm px-2 py-0.5 text-xs font-medium',
                        global ? 'bg-soft text-primary' : 'bg-accent/15 text-amber-800',
                    )}
                >
                    {global ? 'Accès global' : `${value.length} cité${value.length > 1 ? 's' : ''} sélectionnée${value.length > 1 ? 's' : ''}`}
                </span>
            </div>

            <div className="grid grid-cols-1 gap-2 sm:grid-cols-2 xl:grid-cols-3">
                <CarteCite
                    titre="Toutes les cités"
                    icone={<Globe {...ICON} aria-hidden />}
                    actif={global}
                    onChange={() => onChange([])}
                    disabled={disabled}
                />
                {options.map((cite) => (
                    <CarteCite
                        key={cite.id}
                        titre={cite.name}
                        icone={<Building2 {...ICON} aria-hidden />}
                        actif={value.includes(cite.id)}
                        onChange={(coche) => basculer(cite.id, coche)}
                        disabled={disabled}
                        indisponible={cite.name === CITE_INDISPONIBLE}
                    />
                ))}
            </div>

            {error ? (
                <p id="acces_cites-error" role="alert" className="text-xs font-medium text-red-600">
                    {error}
                </p>
            ) : (
                <p id="acces_cites-hint" className="text-xs text-muted">
                    {global
                        ? 'L’utilisateur voit les données de toutes les cités.'
                        : 'L’utilisateur ne voit que les données des cités cochées ; les paramétrages globaux lui sont fermés.'}
                </p>
            )}
        </fieldset>
    );
}

function CarteCite({
    titre,
    description,
    icone,
    actif,
    onChange,
    disabled,
    indisponible = false,
}: {
    titre: string;
    description?: string;
    icone: ReactNode;
    actif: boolean;
    onChange: (coche: boolean) => void;
    disabled: boolean;
    indisponible?: boolean;
}) {
    return (
        <label
            className={cn(
                'flex min-h-12 cursor-pointer items-center gap-3 rounded-brand border px-3 py-2.5 transition-colors',
                'has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-secondary',
                actif ? 'border-primary bg-soft' : 'border-gray-300 bg-white hover:border-secondary',
                disabled && 'cursor-not-allowed opacity-60 hover:border-gray-300',
            )}
        >
            <Checkbox checked={actif} onCheckedChange={(checked) => onChange(checked === true)} disabled={disabled} className="focus-visible:ring-0" />
            <span className={cn('shrink-0', actif ? 'text-primary' : 'text-muted')}>{icone}</span>
            <span className="min-w-0 flex-1">
                <span className={cn('block truncate text-sm', actif ? 'font-medium text-primary' : 'text-gray-800', indisponible && 'text-amber-800')}>
                    {titre}
                </span>
                {description && <span className="block text-xs text-muted">{description}</span>}
            </span>
        </label>
    );
}
