/** A message from the server (App\Notices\Notice::toArray), shown once. */
export type Notice = {
    level: 'success' | 'info' | 'warning' | 'danger';
    title: string;
    body: string | null;
    persistent: boolean;
    links: { label: string; url: string }[];
};

/** What the server shares with every React screen (App\Http\Middleware\HandleInertiaRequests). */
export type SidebarItem = { label: string; url: string; icon: string | null; /** The heading it comes under, in a long module. */ group?: string | null; /** Its place among those a long module shows first; null: under "more". */ short?: number | null; active: boolean };
export type SidebarGroup = { key: string; label: string; /** Trade, Business, or none. */ section: string; icon: string | null; items: SidebarItem[] };

export type SharedProps = {
    app: { name: string; company: string | null; version: string | null; helpUrl: string | null };
    /** Which part of Zanix: the ERP, the owner portal or the customer portal, with its home, profile and sign-out. */
    area: { name: 'app' | 'owner' | 'portal'; home: string; profile: string; logout: string };
    locale: { code: string; dir: 'ltr' | 'rtl'; languages: { code: string; name: string }[] };
    auth: {
        user: { name: string; email: string; isAdmin: boolean; menu: { key: string; label: string; url: string }[] } | null;
        /** Someone from a customer, signed in to the customer portal. */
        portalUser: { name: string; email: string; customer: string | null } | null;
    };
    sidebar: SidebarGroup[];
    strings: Record<string, string>;
    notices: Notice[];
    bell: {
        unread: number;
        items: { id: string; level: Notice['level']; title: string; body: string | null; links: { label: string; url: string }[]; at: string; read: boolean }[];
        readUrl: string;
        clearUrl: string;
    } | null;
    banners: { key: string; text: string; link: { label: string; url: string } | null }[];
    update: { version: string; current: string; waiting: string[]; required: string | null; notesHtml: string; updateUrl: string; laterUrl: string } | null;
    errors: Record<string, string>;
};

/** A field described by the server (App\Forms\Input::toArray), with its current value. */
export type FieldValue = string | number | boolean | File | null;
export type Option = { value: string; label: string; /** What the field shows once chosen, when shorter than the label. */ display?: string };
/** What a search answers: the choices, and for choices a doc type lists itself, what to say when there are none. */
export type Found = Option[] | { options: Option[]; empty?: string | null };
export type Field = {
    type: 'text' | 'textarea' | 'email' | 'number' | 'date' | 'select' | 'toggle' | 'file';
    name: string;
    label: string;
    required: boolean;
    visible: boolean;
    value: FieldValue;
    help?: string;
    default?: FieldValue;
    options?: Option[];
    link?: string;
    searchable?: boolean;
    noEmptyOption?: boolean;
    afterOrEqual?: string;
    live?: boolean;
    min?: number;
    max?: number;
    integer?: boolean;
    maxLength?: number;
    rows?: number;
    accept?: string[];
};

/** A document field as the form describes it (App\Documents\FormLayout). */
export type DocFieldDef = {
    name: string;
    label: string;
    type: 'data' | 'text' | 'int' | 'float' | 'currency' | 'check' | 'date' | 'datetime' | 'select' | 'link' | 'email' | 'phone' | 'password' | 'table' | 'choice';
    required: boolean;
    readOnly: boolean;
    help?: string;
    maxLength?: number;
    options?: Option[];
    link?: string;
    /** The other fields a link's choices depend on, e.g. "company_id". */
    needs?: string[];
    /** Filled from the record another link points at, e.g. "customer_id.territory_id". */
    fetchFrom?: string;
    translatable?: boolean;
    /** Child tables: the line's fields. */
    columns?: DocFieldDef[];
    /** A table's every field, shown when a row is opened (the columns are some of them). */
    rowFields?: DocFieldDef[];
    /** A table: typing one of a row's fields empties others, each always (null) or only while the field named beside it has a value. */
    clears?: Record<string, Record<string, string | null>>;
    /** Its choices come from the doc type (e.g. a payment's open invoices): a dropdown even for text. */
    listed?: boolean;
    /** Buttons over a table that work on the unsaved form (e.g. "Auto allocate"). */
    actions?: { name: string; label: string }[];
    /** A table whose rows are only what the server answers when another field changes (a variant's attributes). */
    filledBy?: { field: string; action: string };
    /** In such a table: filled in, not typed over. */
    fixed?: boolean;
    /** A short table shown in its column, right under the field before it. */
    inline?: boolean;
    /** One question standing for a few fields (DocumentController::formChoices). */
    choices?: FormChoice[];
};
export type FormChoice = {
    value: string;
    label: string;
    help?: string;
    /** It is the current answer when each of these fields has a value (true) or not (false). */
    when: Record<string, boolean>;
    sets: Record<string, unknown>;
    /** Fields hidden under the other answers. */
    shows: string[];
    needs?: string;
    /** What to say when it is left empty. */
    missing?: string;
};
export type FormSection = { label: string | null; columns: DocFieldDef[][] };
export type FormTab = { label: string | null; sections: FormSection[] };
