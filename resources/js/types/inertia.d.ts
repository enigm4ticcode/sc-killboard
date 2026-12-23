declare module '@inertiajs/core' {
    interface PageProps {
        locale: string;
        locales: Record<string, string>;
        /** Every text of the site in this language (lang/<locale>/site.php). */
        messages: Record<string, string>;
        /** The texts of the admin pages (lang/<locale>/admin.php), which only those pages get. */
        adminMessages?: Record<string, string>;
        pageMessages?: Record<string, string>;
        appUrl: string;
        auth: { name: string; avatar: string | null; isAdmin?: true; ban?: { until: string | null } } | null;
        links: { github: string; contact: string; author: { name: string; url: string } };
        flash: { status: string | null; error: string | null };
    }
}

export {};
