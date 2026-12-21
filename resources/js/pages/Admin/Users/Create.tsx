import { AdminLayout } from '@/components/layout/admin-layout';
import { PageHeader } from '@/components/ui/page-header';
import { UserForm, type Option, type PasswordPolicy } from '@/components/users/user-form';

type UsersCreateProps = {
    genres: Option[];
    roles: Option[];
    cites: Option[];
    canAssignRole: boolean;
    telephonePrefixes: string[];
    passwordPolicy: PasswordPolicy;
    storeUrl: string;
    indexUrl: string;
};

export default function UsersCreate({ storeUrl, indexUrl, ...props }: UsersCreateProps) {
    return (
        <AdminLayout title="Nouvel utilisateur">
            <PageHeader title="Nouvel utilisateur" />

            <div className="mx-auto w-full max-w-4xl">
                <UserForm mode="create" submitUrl={storeUrl} cancelUrl={indexUrl} {...props} />
            </div>
        </AdminLayout>
    );
}
