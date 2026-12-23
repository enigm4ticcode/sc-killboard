<?php

namespace App\Enums;

/**
 * What somebody who helps to run the site may do on the admin pages (routes/web.php says which page is for whom).
 */
enum AdminRole: string
{
    /** Everything, choosing sub-admins included. Given with the command accounts:admin only, never on the site. */
    case Full = 'full';

    /** Looks up accounts and kills, bans and unbans. Nothing that cannot be undone. */
    case Sub = 'sub';
}
