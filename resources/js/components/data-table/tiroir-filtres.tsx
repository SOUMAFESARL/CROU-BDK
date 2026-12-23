import { SlidersHorizontal, X, type LucideIcon } from "lucide-react";
import {
    Children,
    createContext,
    Fragment,
    isValidElement,
    useContext,
    useState,
    type ReactNode,
} from "react";
import { ICON } from "@/components/layout/app-sidebar";
import { Button } from "@/components/ui/button";
import { Field } from "@/components/ui/field";
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from "@/components/ui/select";
import {
    Sheet,
    SheetClose,
    SheetContent,
    SheetDescription,
    SheetTitle,
} from "@/components/ui/sheet";

export type OptionFiltre = { id: string; name: string };

const TOUS = "all";

/** Jusqu'à ce nombre de champs, les filtres sont affichés dans la barre de la liste ; au-delà, dans le tiroir. */
const MAX_FILTRES_DANS_LA_BARRE = 3;

/** Vrai quand les `ChoixFiltre` sont affichés dans la barre (sans libellé au-dessus). */
const DansLaBarre = createContext(false);

/** Nombre de `ChoixFiltre` parmi les enfants, fragments compris. */
function compterChoix(children: ReactNode): number {
    return Children.toArray(children).reduce<number>((total, enfant) => {
        if (!isValidElement<{ children?: ReactNode }>(enfant)) return total;
        if (enfant.type === ChoixFiltre) return total + 1;
        return enfant.type === Fragment
            ? total + compterChoix(enfant.props.children)
            : total;
    }, 0);
}

/**
 * Bouton « Filtres » de la barre d'une liste : ouvre le tiroir des filtres ; la pastille donne le nombre de filtres
 * du tiroir en cours.
 */
function BoutonFiltres({
    actifs,
    onClick,
}: {
    actifs: number;
    onClick: () => void;
}) {
    return (
        <Button
            variant="outline"
            className="h-10 self-start sm:self-auto"
            onClick={onClick}
        >
            <SlidersHorizontal {...ICON} aria-hidden />
            Filtres
            {actifs > 0 && (
                <span className="rounded-sm bg-primary px-1.5 text-xs leading-5 font-medium text-white tabular-nums">
                    {actifs}
                </span>
            )}
        </Button>
    );
}

/**
 * Liste déroulante d'un filtre, enfant direct (ou dans un fragment) de `FiltresListe` : libellé au-dessus dans le
 * tiroir, libellé pour lecteur d'écran seulement dans la barre. « Tous » vaut la chaîne vide.
 */
export function ChoixFiltre({
    id,
    valeur,
    onChange,
    label,
    tous,
    options,
    icone: Icone,
    disabled,
}: {
    id: string;
    valeur: string;
    onChange: (valeur: string) => void;
    label: string;
    tous: string;
    options: OptionFiltre[];
    icone: LucideIcon;
    disabled?: boolean;
}) {
    const dansLaBarre = useContext(DansLaBarre);
    const liste = (
        <Select
            disabled={disabled}
            value={valeur || TOUS}
            onValueChange={(value) => onChange(value === TOUS ? "" : value)}
        >
            <SelectTrigger
                id={id}
                aria-label={dansLaBarre ? label : undefined}
                className={dansLaBarre ? "h-10 w-full sm:w-60" : "h-10 w-full"}
            >
                <span className="flex min-w-0 items-center gap-2">
                    <Icone
                        {...ICON}
                        className="shrink-0 text-primary"
                        aria-hidden
                    />
                    <SelectValue />
                </span>
            </SelectTrigger>
            <SelectContent>
                <SelectItem value={TOUS}>{tous}</SelectItem>
                {options.map((option) => (
                    <SelectItem key={option.id} value={option.id}>
                        {option.name}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );

    return dansLaBarre ? (
        liste
    ) : (
        <Field id={id} label={label}>
            {liste}
        </Field>
    );
}

type TiroirFiltresProps = {
    ouvert: boolean;
    onOpenChange: (ouvert: boolean) => void;
    /** Liste filtrée, affichée au-dessus du titre (« Liste des chambres »). */
    sujet: string;
    /** Nombre de filtres du tiroir en cours (« Effacer les filtres » désactivé à 0). */
    actifs: number;
    onEffacer: () => void;
    /** Libellé du bouton qui ferme le tiroir (« Voir 12 chambres »). */
    voir: string;
    children: ReactNode;
};

/**
 * Filtres d'une liste, à placer dans sa barre : affichés directement jusqu'à trois champs, sinon rangés dans un tiroir
 * ouvert par le bouton « Filtres ».
 */
export function FiltresListe({
    children,
    ...tiroir
}: Omit<TiroirFiltresProps, "ouvert" | "onOpenChange">) {
    const [ouvert, setOuvert] = useState(false);

    if (compterChoix(children) <= MAX_FILTRES_DANS_LA_BARRE) {
        return <DansLaBarre value={true}>{children}</DansLaBarre>;
    }

    return (
        <>
            <BoutonFiltres
                actifs={tiroir.actifs}
                onClick={() => setOuvert(true)}
            />
            <TiroirFiltres ouvert={ouvert} onOpenChange={setOuvert} {...tiroir}>
                {children}
            </TiroirFiltres>
        </>
    );
}

/**
 * Tiroir (à droite) des filtres d'une liste : chaque choix recharge la liste aussitôt ; « Effacer les filtres » vide
 * ceux du tiroir, le bouton principal (« Voir N … ») ferme le tiroir.
 */
function TiroirFiltres({
    ouvert,
    onOpenChange,
    sujet,
    actifs,
    onEffacer,
    voir,
    children,
}: TiroirFiltresProps) {
    return (
        <Sheet open={ouvert} onOpenChange={onOpenChange}>
            <SheetContent
                side="right"
                showCloseButton={false}
                className="w-full gap-0 p-0 sm:max-w-sm"
            >
                <header className="flex items-start gap-3 border-b px-5 py-4">
                    <span
                        className="flex size-11 shrink-0 items-center justify-center rounded-brand bg-soft text-primary"
                        aria-hidden
                    >
                        <SlidersHorizontal {...ICON} />
                    </span>
                    <div className="min-w-0 flex-1">
                        <SheetDescription className="text-xs text-muted">
                            {sujet}
                        </SheetDescription>
                        <SheetTitle className="truncate text-lg font-medium text-gray-900">
                            Filtres
                        </SheetTitle>
                    </div>
                    <SheetClose className="inline-flex size-8 cursor-pointer items-center justify-center rounded-brand text-muted transition-colors hover:bg-soft hover:text-primary focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none">
                        <X {...ICON} />
                        <span className="sr-only">Fermer</span>
                    </SheetClose>
                </header>

                <div className="min-h-0 flex-1 space-y-4 overflow-y-auto px-5 py-5">
                    {children}
                </div>

                <footer className="flex items-center gap-3 border-t px-5 py-4">
                    <Button
                        variant="ghost"
                        disabled={actifs === 0}
                        onClick={onEffacer}
                    >
                        Effacer les filtres
                    </Button>
                    <Button
                        className="ml-auto"
                        onClick={() => onOpenChange(false)}
                    >
                        {voir}
                    </Button>
                </footer>
            </SheetContent>
        </Sheet>
    );
}
