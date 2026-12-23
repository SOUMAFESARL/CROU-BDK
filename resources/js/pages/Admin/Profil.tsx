import { CalendarClock, Camera, Loader2, Mail, Phone, ShieldCheck, Trash2, User } from 'lucide-react';
import { useRef, useState, type ChangeEvent } from 'react';
import { toast } from 'sonner';
import { FormulaireMotDePasse } from '@/components/auth/formulaire-mot-de-passe';
import { AdminLayout } from '@/components/layout/admin-layout';
import { ICON } from '@/components/layout/app-sidebar';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { PageHeader } from '@/components/ui/page-header';
import { DetailItem } from '@/components/users/detail-item';
import { envoyer } from '@/lib/inertia-form';
import { formatTelephone } from '@/lib/telephone';
import { initiales } from '@/lib/text';
import type { ReglesMotDePasse } from '@/schemas/etudiant-profil';

type ProfilProps = {
    user: {
        name: string;
        civilite: string | null;
        role: string | null;
        email: string | null;
        telephone: string | null;
        createdAt: string | null;
        /** Adresse de la photo ; null : initiales. */
        photo: string | null;
    };
    reglesMotDePasse: ReglesMotDePasse;
    urls: { motDePasse: string; photo: string };
};

const vide = <span className="font-normal text-muted">Non renseigné</span>;

/** Page « Mon profil » de l'administration : photo et mot de passe modifiables, le reste en lecture seule. */
export default function Profil({ user, reglesMotDePasse, urls }: ProfilProps) {
    return (
        <AdminLayout title="Mon profil">
            <PageHeader title="Mon profil" />

            <div className="mx-auto flex w-full max-w-4xl flex-col gap-6">
                <section className="rounded-brand border bg-white">
                    <PhotoProfil user={user} url={urls.photo} />
                    <div className="p-4 md:p-6">
                        <h2 className="mb-4 text-base font-medium text-gray-900">Informations du compte</h2>
                        <dl className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            <DetailItem icon={User} label="Civilité">
                                {user.civilite ?? vide}
                            </DetailItem>
                            <DetailItem icon={User} label="Nom complet">
                                {user.name}
                            </DetailItem>
                            <DetailItem icon={ShieldCheck} label="Rôle">
                                {user.role ?? vide}
                            </DetailItem>
                            <DetailItem icon={Mail} label="Adresse e-mail">
                                {user.email ?? vide}
                            </DetailItem>
                            <DetailItem icon={Phone} label="Téléphone">
                                {user.telephone ? <span className="tabular-nums">+225 {formatTelephone(user.telephone)}</span> : vide}
                            </DetailItem>
                            <DetailItem icon={CalendarClock} label="Compte créé le">
                                {user.createdAt ? new Intl.DateTimeFormat('fr-FR', { dateStyle: 'long' }).format(new Date(user.createdAt)) : vide}
                            </DetailItem>
                        </dl>
                    </div>
                </section>

                <section className="rounded-brand border bg-white p-4 md:p-6">
                    <h2 className="text-base font-medium text-gray-900">Modifier mon mot de passe</h2>
                    <p className="mt-1 mb-5 text-sm text-muted">Vous resterez connecté sur cet appareil après la modification.</p>
                    <FormulaireMotDePasse regles={reglesMotDePasse} url={urls.motDePasse} />
                </section>
            </div>
        </AdminLayout>
    );
}

const TYPES_PHOTO = ['image/jpeg', 'image/png', 'image/webp'];
const TAILLE_MAX = 2 * 1024 * 1024;

/** Photo (ou initiales), nom et rôle ; la photo choisie est envoyée aussitôt. */
function PhotoProfil({ user, url }: { user: ProfilProps['user']; url: string }) {
    const champ = useRef<HTMLInputElement>(null);
    const [envoi, setEnvoi] = useState(false);
    const [confirmation, setConfirmation] = useState(false);

    async function choisir(event: ChangeEvent<HTMLInputElement>) {
        const photo = event.target.files?.[0];
        event.target.value = ''; // permet de rechoisir le même fichier
        if (!photo) return;
        if (!TYPES_PHOTO.includes(photo.type)) {
            toast.error('Utilisez une photo JPEG, PNG ou WebP.');
            return;
        }
        if (photo.size > TAILLE_MAX) {
            toast.error('La photo ne doit pas dépasser 2 Mo.');
            return;
        }
        setEnvoi(true);
        await envoyer(url, { photo }, { forceFormData: true });
        setEnvoi(false);
    }

    async function retirer() {
        setEnvoi(true);
        await envoyer(url, {}, { method: 'delete' });
        setEnvoi(false);
        setConfirmation(false);
    }

    return (
        <div className="flex flex-col gap-4 border-b p-4 sm:flex-row sm:items-center sm:justify-between md:p-6">
            <div className="flex min-w-0 items-center gap-4">
                <Avatar className="size-20">
                    {user.photo && <AvatarImage src={user.photo} alt="Votre photo de profil" className="object-cover" />}
                    <AvatarFallback className="bg-primary text-2xl font-medium text-white">{initiales(user.name)}</AvatarFallback>
                </Avatar>
                <div className="min-w-0">
                    <p className="truncate text-lg font-medium text-gray-900">{user.name}</p>
                    <p className="mt-1 inline-flex items-center gap-1.5 text-sm text-muted">
                        <ShieldCheck {...ICON} aria-hidden />
                        {user.role ?? 'Rôle non renseigné'}
                    </p>
                </div>
            </div>

            <div className="sm:shrink-0">
                <div className="flex flex-col gap-2 sm:flex-row">
                    {user.photo && (
                        <Button
                            type="button"
                            variant="outline"
                            className="h-10 font-medium text-red-700 hover:bg-red-50 hover:text-red-700"
                            disabled={envoi}
                            onClick={() => setConfirmation(true)}
                        >
                            <Trash2 {...ICON} aria-hidden />
                            Retirer
                        </Button>
                    )}
                    <Button type="button" className="h-10 font-medium" disabled={envoi} onClick={() => champ.current?.click()}>
                        {envoi ? <Loader2 {...ICON} className="animate-spin" aria-hidden /> : <Camera {...ICON} aria-hidden />}
                        {user.photo ? 'Changer la photo' : 'Ajouter une photo'}
                    </Button>
                </div>
                <input ref={champ} type="file" accept={TYPES_PHOTO.join(',')} hidden onChange={choisir} />
            </div>

            <AlertDialog open={confirmation} onOpenChange={(ouvert) => !ouvert && !envoi && setConfirmation(false)}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>Retirer votre photo ?</AlertDialogTitle>
                        <AlertDialogDescription>Vos initiales seront affichées à la place.</AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel asChild>
                            <Button variant="outline" size="sm" className="h-10" disabled={envoi}>
                                Annuler
                            </Button>
                        </AlertDialogCancel>
                        <AlertDialogAction asChild>
                            <Button
                                size="sm"
                                className="h-10 bg-red-600 hover:bg-red-700"
                                disabled={envoi}
                                onClick={(event) => {
                                    event.preventDefault();
                                    void retirer();
                                }}
                            >
                                Retirer
                            </Button>
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </div>
    );
}
