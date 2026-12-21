import { AdminLayout } from '@/components/layout/admin-layout';
import { PageHeader } from '@/components/ui/page-header';
import { UserForm, type Option, type PasswordPolicy, type UserFormValues } from '@/components/users/user-form';

type UsersEditProps = {
    user: Omit<UserFormValues, 'password'> & { id: string };
    genres: Option[];
    roles: Option[];
    cites: Option[];
    canAssignRole: boolean;
    telephonePrefixes: string[];
    passwordPolicy: PasswordPolicy;
    updateUrl: string;
    cancelUrl: string;
};

export default function UsersEdit({ user, updateUrl, cancelUrl, ...props }: UsersEditProps) {
    const { id, ...initialValues } = user;

    return (
        <AdminLayout title="Modifier l'utilisateur">
            <PageHeader title="Modifier l'utilisateur" />

            <div className="mx-auto w-full max-w-4xl">
                <UserForm key={id} mode="edit" submitUrl={updateUrl} cancelUrl={cancelUrl} initialValues={initialValues} {...props} />
            </div>
        </AdminLayout>
    );
}
