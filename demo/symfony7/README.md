# CRM Kit Bundle demo (Symfony 7.4)

FrankenPHP worker mode (kernel kept alive, not reset), MySQL 8.4, UiKit + FormKit. Start it with
`make up` and open http://localhost:8263.

Sign in as `ana` (view), `mia` (edit) or `admin` (manage); the password is `demo` for all three. The CRM lives
under `/crm` (companies, contacts, import, tags, custom fields, settings). The demo's own "projects" module
(`src/Crm/DemoProjects.php`) shows the two host extension points of the 360° page: a host object type the CRM links
to by id (`P-1`, `P-2`, `P-3`) and a panel listing the projects linked to a company. `src/Crm/DemoActors.php` is the
actor directory (record owners). The entrypoint creates the tables with `doctrine:schema:update --em=nowo_crm_kit`.

0.17.0: **Forecast** and **Goals** (pipeline and forecast on). `src/Crm/DemoTeams.php` is the team directory: *Sales
North* (Ada manages, Mia and Ana are members) and *Sales South* (Mia manages, Ana is a member; two members, below the
default minimum of three, so Ana sees "too small to show team figures" there). `admin` sees every line, closes periods
and manages goals; `mia` sees her own line and Sales South's members; `ana` her own line and Sales North's totals. The
demo seeds nothing: create a funnel and a deal with an expected close date in the current month, then change its
forecast category from the deal page (*Forecast* row → *Change*, *History*) and add a goal from **Goals → New goal**.
The time zone and fiscal start month are on the Settings page (Europe/Madrid by default here).
