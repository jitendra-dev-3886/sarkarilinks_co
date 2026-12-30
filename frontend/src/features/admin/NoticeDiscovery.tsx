import { useState, type FormEvent } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { staffApi } from "../../api/session";
import { categories } from "../../api/content";

interface NoticeSource {
  id: number;
  name: string;
  base_url: string;
  source_type: string;
  category: string | null;
  fetch_method: string;
  fetch_interval: number;
  priority: number;
  is_active: boolean;
  robots_status: string;
  permission_status: string;
  last_fetched_at: string | null;
  last_success_at: string | null;
  last_error: string | null;
  failed_fetches_count?: number;
}

interface FetchLog {
  id: number;
  status: string;
  items_found: number;
  items_created: number;
  duplicates_skipped: number;
  error_message: string | null;
  started_at: string;
}

interface DiscoveredNotice {
  id: number;
  title: string;
  organization: string | null;
  category: string;
  summary: string | null;
  advertisement_number: string | null;
  total_vacancies: string | null;
  qualification: string | null;
  application_closing_date: string | null;
  discovery_url: string;
  official_source_name: string | null;
  official_url: string | null;
  official_pdf_url: string | null;
  verification_status: string;
  verification_notes: string | null;
  verified_at?: string | null;
  verifier?: { id: number; name: string } | null;
  verification_evidence?: { is_expired?: boolean; last_seen_at?: string; [key: string]: unknown } | null;
  possible_duplicate_of_id: number | null;
  missing_fields: string[] | null;
  discovered_at: string | null;
  source?: { id: number; name: string; source_type: string };
  content?: { id: number; slug: string; status: string } | null;
}

interface Summary {
  total_sources: number;
  active_sources: number;
  failed_sources: number;
  discovered_notices: number;
  pending_verification: number;
  verified_notices: number;
  partially_verified_notices: number;
  rejected_notices: number;
  duplicate_warnings: number;
}

export function NoticeSourcesPanel() {
  const client = useQueryClient();
  const [showForm, setShowForm] = useState(false);
  const [showDirectory, setShowDirectory] = useState(false);
  const [dirSearch, setDirSearch] = useState("");
  const [dirGroup, setDirGroup] = useState("");
  const [srcSearch, setSrcSearch] = useState("");
  const [srcStatus, setSrcStatus] = useState("");
  const [srcPerm, setSrcPerm] = useState("");
  const [srcRobots, setSrcRobots] = useState("");
  const [selectedUrls, setSelectedUrls] = useState<string[]>([]);
  const [logsFor, setLogsFor] = useState<number | null>(null);
  const [testResult, setTestResult] = useState<string | null>(null);

  const directory = useQuery({
    queryKey: ["admin", "notice-sources-directory"],
    queryFn: () =>
      staffApi<{
        data: Array<{
          name: string;
          base_url: string;
          domain: string;
          group: string;
          category: string;
          endpoint_status: string;
          already_imported: boolean;
        }>;
      }>("/admin/notice-sources/directory"),
    enabled: showDirectory,
  });

  const bulkImportMutation = useMutation({
    mutationFn: (urls?: string[]) =>
      staffApi<{ data: { imported: number; skipped: number } }>(
        "/admin/notice-sources/directory/import",
        "POST",
        urls ? { urls } : {},
      ),
    onSuccess: async (res) => {
      setTestResult(
        `Bulk import complete: ${res.data.imported} imported (disabled for review), ${res.data.skipped} skipped.`,
      );
      setSelectedUrls([]);
      await client.invalidateQueries({ queryKey: ["admin", "notice-sources"] });
      await client.invalidateQueries({
        queryKey: ["admin", "notice-sources-directory"],
      });
    },
  });

  const sources = useQuery({
    queryKey: ["admin", "notice-sources"],
    queryFn: () => staffApi<{ data: NoticeSource[] }>("/admin/notice-sources"),
  });

  const logs = useQuery({
    queryKey: ["admin", "notice-source-logs", logsFor],
    queryFn: () =>
      staffApi<{ data: FetchLog[] }>(`/admin/notice-sources/${logsFor}/logs`),
    enabled: logsFor !== null,
  });

  const createMutation = useMutation({
    mutationFn: (body: Record<string, unknown>) =>
      staffApi("/admin/notice-sources", "POST", body),
    onSuccess: async () => {
      setShowForm(false);
      await client.invalidateQueries({ queryKey: ["admin", "notice-sources"] });
    },
  });

  const toggleMutation = useMutation({
    mutationFn: ({ id, is_active }: { id: number; is_active: boolean }) =>
      staffApi(`/admin/notice-sources/${id}`, "PUT", { is_active }),
    onSuccess: async () => {
      await client.invalidateQueries({ queryKey: ["admin", "notice-sources"] });
    },
  });

  const updateMutation = useMutation({
    mutationFn: ({
      id,
      body,
    }: {
      id: number;
      body: Partial<Pick<NoticeSource, "is_active" | "permission_status" | "robots_status">>;
    }) => staffApi(`/admin/notice-sources/${id}`, "PUT", body),
    onSuccess: async () => {
      setTestResult("Source eligibility updated and audited.");
      await client.invalidateQueries({ queryKey: ["admin", "notice-sources"] });
    },
  });

  const testMutation = useMutation({
    mutationFn: (id: number) =>
      staffApi<{
        data: {
          status: string;
          items_found: number;
          items_created: number;
          error: string | null;
        };
      }>(`/admin/notice-sources/${id}/test`, "POST", {}),
    onSuccess: (res) => {
      setTestResult(
        `Status: ${res.data.status} | Found: ${res.data.items_found} | Would create: ${res.data.items_created}${res.data.error ? ` | Error: ${res.data.error}` : ""}`,
      );
    },
  });

  function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    createMutation.mutate({
      name: String(form.get("name")),
      base_url: String(form.get("base_url")),
      source_type: String(form.get("source_type")),
      category: String(form.get("category")) || null,
      fetch_method: String(form.get("fetch_method")),
      fetch_interval: Number(form.get("fetch_interval") || 360),
      priority: Number(form.get("priority") || 5),
      robots_status: String(form.get("robots_status")),
      permission_status: String(form.get("permission_status")),
      is_active: form.get("is_active") === "on",
    });
  }

  return (
    <section className="panel">
      <div className="panel-heading">
        <div>
          <h2>Notice Sources</h2>
          <p className="muted">
            Manage permitted official government and discovery sources. Never
            auto-publishes.
          </p>
        </div>
        <div style={{ display: "flex", gap: "8px", flexWrap: "wrap" }}>
          <button
            type="button"
            className="secondary"
            onClick={() => setShowDirectory((v) => !v)}
          >
            {showDirectory ? "Hide directory" : "Government directory"}
          </button>
          <button type="button" onClick={() => setShowForm((v) => !v)}>
            {showForm ? "Cancel" : "+ Add source"}
          </button>
        </div>
      </div>

      {showDirectory && (
        <div className="feedback" role="region" aria-label="Government source directory">
          <h3>Government Source Directory (imported disabled for review)</h3>
          <div className="filter-controls">
            <label>
              Search
              <input
                value={dirSearch}
                onChange={(e) => setDirSearch(e.target.value)}
                placeholder="Search UPSC, SSC, Banking, State PSC..."
              />
            </label>
            <label>
              Group
              <select
                value={dirGroup}
                onChange={(e) => setDirGroup(e.target.value)}
              >
                <option value="">All groups</option>
                {[
                  "Central",
                  "Banking",
                  "Railways",
                  "Education",
                  "Defence",
                  "PSU",
                  "Scholarships",
                  "Schemes",
                  "State PSC",
                ].map((g) => (
                  <option key={g} value={g}>
                    {g}
                  </option>
                ))}
              </select>
            </label>
          </div>
          <div style={{ display: "flex", gap: "8px", margin: "10px 0", flexWrap: "wrap" }}>
            <button
              type="button"
              disabled={bulkImportMutation.isPending || selectedUrls.length === 0}
              onClick={() => bulkImportMutation.mutate(selectedUrls)}
            >
              Import Selected ({selectedUrls.length})
            </button>
            <button
              type="button"
              className="secondary"
              disabled={bulkImportMutation.isPending}
              onClick={() => bulkImportMutation.mutate(undefined)}
            >
              Import All
            </button>
          </div>
          {directory.isPending && <p>Loading directory…</p>}
          {directory.data && (
            <div className="table-scroll">
              <table>
                <thead>
                  <tr>
                    <th>Select</th>
                    <th>Organization</th>
                    <th>Group</th>
                    <th>Status</th>
                  </tr>
                </thead>
                <tbody>
                  {directory.data.data
                    .filter(
                      (item) =>
                        (!dirGroup || item.group === dirGroup) &&
                        (!dirSearch ||
                          item.name.toLowerCase().includes(dirSearch.toLowerCase()) ||
                          item.domain.toLowerCase().includes(dirSearch.toLowerCase())),
                    )
                    .map((item) => (
                      <tr key={item.base_url}>
                        <td>
                          <input
                            type="checkbox"
                            disabled={item.already_imported}
                            checked={selectedUrls.includes(item.base_url)}
                            onChange={(e) =>
                              setSelectedUrls((prev) =>
                                e.target.checked
                                  ? [...prev, item.base_url]
                                  : prev.filter((u) => u !== item.base_url),
                              )
                            }
                          />
                        </td>
                        <td>
                          <strong>{item.name}</strong>
                          <br />
                          <small>{item.base_url}</small>
                        </td>
                        <td>{item.group}</td>
                        <td>
                          {item.already_imported
                            ? "Already imported"
                            : item.endpoint_status}
                        </td>
                      </tr>
                    ))}
                </tbody>
              </table>
            </div>
          )}
        </div>
      )}

      {testResult && (
        <p className="feedback" role="status">
          {testResult}
        </p>
      )}
      {createMutation.error && (
        <p className="admin-error" role="alert">
          {createMutation.error.message}
        </p>
      )}

      {showForm && (
        <form onSubmit={handleSubmit} className="settings-form">
          <label>
            Source name
            <input name="name" required placeholder="e.g. UPSC Official RSS" />
          </label>
          <label>
            HTTPS feed / page URL
            <input
              name="base_url"
              type="url"
              required
              placeholder="https://upsc.gov.in/rss.xml"
            />
          </label>
          <label>
            Source type
            <select name="source_type" defaultValue="official_government">
              <option value="official_government">Official government</option>
              <option value="rss">RSS feed</option>
              <option value="api">Public API</option>
              <option value="html">Permitted HTML</option>
              <option value="competitor">Competitor (discovery only)</option>
            </select>
          </label>
          <label>
            Default category
            <select name="category" defaultValue="jobs">
              {categories.map(([slug, label]) => (
                <option key={slug} value={slug}>
                  {label}
                </option>
              ))}
            </select>
          </label>
          <label>
            Fetch method
            <select name="fetch_method" defaultValue="rss">
              <option value="rss">RSS / Atom</option>
              <option value="api">JSON API</option>
              <option value="html">HTML links</option>
            </select>
          </label>
          <label>
            Permission status
            <select name="permission_status" defaultValue="pending">
              <option value="pending">Pending review</option>
              <option value="approved">Approved</option>
              <option value="denied">Denied</option>
            </select>
          </label>
          <label>
            Robots status
            <select name="robots_status" defaultValue="unknown">
              <option value="unknown">Unknown</option>
              <option value="allowed">Allowed</option>
              <option value="disallowed">Disallowed</option>
            </select>
          </label>
          <label>
            Interval (minutes)
            <input
              name="fetch_interval"
              type="number"
              min={15}
              max={10080}
              defaultValue={360}
            />
          </label>
          <label>
            Priority (1–10)
            <input
              name="priority"
              type="number"
              min={1}
              max={10}
              defaultValue={5}
            />
          </label>
          <label className="checkbox-label">
            <input name="is_active" type="checkbox" />
            <span>Enable source immediately</span>
          </label>
          <button disabled={createMutation.isPending}>
            {createMutation.isPending ? "Saving…" : "Save source"}
          </button>
        </form>
      )}

      {sources.isPending && <p role="status">Loading sources…</p>}
      {sources.error && (
        <p className="admin-error" role="alert">
          {sources.error.message}
        </p>
      )}

      {sources.data?.data.length === 0 && (
        <p className="muted">
          No discovery sources configured yet. Add an official government RSS,
          API, or permitted HTML source above.
        </p>
      )}

      {sources.data && sources.data.data.length > 0 && (() => {
        const allSources = sources.data.data;
        const filteredSources = allSources.filter((src) => {
          const q = srcSearch.trim().toLowerCase();
          const matchQ =
            !q ||
            src.name.toLowerCase().includes(q) ||
            src.base_url.toLowerCase().includes(q) ||
            src.source_type.toLowerCase().includes(q);
          const matchStatus =
            !srcStatus ||
            (srcStatus === "active" ? src.is_active : !src.is_active);
          const matchPerm = !srcPerm || src.permission_status === srcPerm;
          const matchRobots = !srcRobots || src.robots_status === srcRobots;
          return matchQ && matchStatus && matchPerm && matchRobots;
        });
        return (
          <>
            <div className="filter-controls" role="search" aria-label="Filter notice sources">
              <label>
                Search sources
                <input
                  value={srcSearch}
                  onChange={(e) => setSrcSearch(e.target.value)}
                  placeholder="Search name, URL or type..."
                />
              </label>
              <label>
                Status
                <select value={srcStatus} onChange={(e) => setSrcStatus(e.target.value)}>
                  <option value="">All statuses</option>
                  <option value="active">Active</option>
                  <option value="disabled">Disabled</option>
                </select>
              </label>
              <label>
                Permission
                <select value={srcPerm} onChange={(e) => setSrcPerm(e.target.value)}>
                  <option value="">All permissions</option>
                  <option value="approved">Approved</option>
                  <option value="pending">Pending</option>
                  <option value="denied">Denied</option>
                </select>
              </label>
              <label>
                Robots
                <select value={srcRobots} onChange={(e) => setSrcRobots(e.target.value)}>
                  <option value="">All robots</option>
                  <option value="allowed">Allowed</option>
                  <option value="unknown">Unknown</option>
                  <option value="disallowed">Disallowed</option>
                </select>
              </label>
            </div>
            <p className="muted" style={{ margin: "0 0 8px", fontSize: "0.84rem" }}>
              Showing <strong>{filteredSources.length}</strong> of{" "}
              <strong>{allSources.length}</strong> source(s)
            </p>
            <div className="table-scroll">
              <table>
                <thead>
                  <tr>
                    <th>Name</th>
                    <th>Type / Method</th>
                    <th>Permission / Robots</th>
                    <th>Status</th>
                    <th>Last success / Error</th>
                    <th>Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {filteredSources.length === 0 && (
                    <tr>
                      <td colSpan={6} style={{ textAlign: "center", padding: "20px" }}>
                        No sources match your search/filters.
                      </td>
                    </tr>
                  )}
                  {filteredSources.map((src) => (
                    <tr key={src.id}>
                      <td>
                        <strong>{src.name}</strong>
                        <br />
                        <small>{src.base_url}</small>
                      </td>
                      <td>
                        {src.source_type} / {src.fetch_method}
                      </td>
                      <td>
                        <div style={{ display: "flex", flexDirection: "column", gap: "4px", fontSize: "0.8rem" }}>
                          <label style={{ display: "flex", alignItems: "center", gap: "6px" }}>
                            <span>Permission:</span>
                            <select
                              aria-label={`Permission status for ${src.name}`}
                              value={src.permission_status}
                              onChange={(e) =>
                                updateMutation.mutate({
                                  id: src.id,
                                  body: { permission_status: e.target.value },
                                })
                              }
                            >
                              <option value="pending">pending</option>
                              <option value="approved">approved</option>
                              <option value="denied">denied</option>
                            </select>
                          </label>
                          <label style={{ display: "flex", alignItems: "center", gap: "6px" }}>
                            <span>Robots:</span>
                            <select
                              aria-label={`Robots status for ${src.name}`}
                              value={src.robots_status}
                              onChange={(e) =>
                                updateMutation.mutate({
                                  id: src.id,
                                  body: { robots_status: e.target.value },
                                })
                              }
                            >
                              <option value="unknown">unknown</option>
                              <option value="allowed">allowed</option>
                              <option value="disallowed">disallowed</option>
                            </select>
                          </label>
                        </div>
                      </td>
                      <td>
                        {src.is_active ? "Active" : "Disabled"}
                        <div
                          style={{
                            marginTop: "4px",
                            fontSize: "0.75rem",
                            fontWeight: 600,
                            color:
                              src.is_active &&
                              src.permission_status === "approved" &&
                              src.robots_status === "allowed"
                                ? "#15803d"
                                : "#b45309",
                          }}
                        >
                          {src.is_active &&
                          src.permission_status === "approved" &&
                          src.robots_status === "allowed"
                            ? "Eligible for fetch"
                            : `Blocked: ${[
                                !src.is_active && "inactive",
                                src.permission_status !== "approved" &&
                                  `permission ${src.permission_status}`,
                                src.robots_status !== "allowed" &&
                                  `robots ${src.robots_status}`,
                              ]
                                .filter(Boolean)
                                .join(", ")}`}
                        </div>
                      </td>
                      <td>
                        <div>
                          <small>
                            <strong>Last attempted:</strong>{" "}
                            {src.last_fetched_at &&
                            !Number.isNaN(new Date(src.last_fetched_at).getTime())
                              ? new Date(src.last_fetched_at).toLocaleString()
                              : "Never"}
                          </small>
                        </div>
                        <div>
                          <small>
                            <strong>Last success:</strong>{" "}
                            {src.last_success_at &&
                            !Number.isNaN(new Date(src.last_success_at).getTime())
                              ? new Date(src.last_success_at).toLocaleString()
                              : "Never"}
                          </small>
                        </div>
                        <div>
                          <small>
                            <strong>Failed fetches (all time):</strong>{" "}
                            {src.failed_fetches_count ?? 0}
                          </small>
                        </div>
                        {src.last_error && (
                          <div className="admin-error">{src.last_error}</div>
                        )}
                      </td>
                      <td>
                        <button
                          type="button"
                          className="secondary"
                          onClick={() =>
                            toggleMutation.mutate({
                              id: src.id,
                              is_active: !src.is_active,
                            })
                          }
                        >
                          {src.is_active ? "Disable" : "Enable"}
                        </button>{" "}
                        <button
                          type="button"
                          className="secondary"
                          onClick={() => testMutation.mutate(src.id)}
                        >
                          Test
                        </button>{" "}
                        <button
                          type="button"
                          className="secondary"
                          onClick={() =>
                            setLogsFor(logsFor === src.id ? null : src.id)
                          }
                        >
                          Logs
                        </button>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </>
        );
      })()}

      {logsFor !== null && (
        <div className="feedback">
          <h3>Fetch logs (Source #{logsFor})</h3>
          {logs.isPending && <p>Loading logs…</p>}
          {logs.data?.data.length === 0 && <p>No fetch logs yet.</p>}
          {logs.data && logs.data.data.length > 0 && (
            <ul>
              {logs.data.data.map((log) => (
                <li key={log.id}>
                  <strong>{log.status}</strong> · found={log.items_found},
                  created={log.items_created}, dup={log.duplicates_skipped} ·{" "}
                  {new Date(log.started_at).toLocaleString()}
                  {log.error_message ? ` — ${log.error_message}` : ""}
                </li>
              ))}
            </ul>
          )}
        </div>
      )}
    </section>
  );
}

export function NoticeVerificationPanel() {
  const client = useQueryClient();
  const [statusFilter, setStatusFilter] = useState("");
  const [categoryFilter, setCategoryFilter] = useState("");
  const [selected, setSelected] = useState<DiscoveredNotice | null>(null);

  const summary = useQuery({
    queryKey: ["admin", "discovered-notices-summary"],
    queryFn: () =>
      staffApi<{ data: Summary }>("/admin/discovered-notices/summary"),
  });

  const params = new URLSearchParams();
  if (statusFilter) params.set("verification_status", statusFilter);
  if (categoryFilter) params.set("category", categoryFilter);

  const notices = useQuery({
    queryKey: ["admin", "discovered-notices", statusFilter, categoryFilter],
    queryFn: () =>
      staffApi<{ data: DiscoveredNotice[] }>(
        `/admin/discovered-notices?${params}`,
      ),
  });

  const verifyMutation = useMutation({
    mutationFn: ({
      id,
      body,
    }: {
      id: number;
      body: Record<string, unknown>;
    }) => staffApi(`/admin/discovered-notices/${id}/verify`, "POST", body),
    onSuccess: async () => {
      setSelected(null);
      await client.invalidateQueries({
        queryKey: ["admin", "discovered-notices"],
      });
      await client.invalidateQueries({
        queryKey: ["admin", "discovered-notices-summary"],
      });
    },
  });

  const draftMutation = useMutation({
    mutationFn: (id: number) =>
      staffApi(`/admin/discovered-notices/${id}/import-draft`, "POST", {}),
    onSuccess: async () => {
      await client.invalidateQueries({
        queryKey: ["admin", "discovered-notices"],
      });
    },
  });

  function handleVerify(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!selected) return;
    const form = new FormData(event.currentTarget);
    verifyMutation.mutate({
      id: selected.id,
      body: {
        verification_status: String(form.get("verification_status")),
        official_source_name: String(form.get("official_source_name")) || null,
        official_url: String(form.get("official_url")) || null,
        official_pdf_url: String(form.get("official_pdf_url")) || null,
        verification_notes: String(form.get("verification_notes")),
      },
    });
  }

  return (
    <section className="panel">
      <div className="panel-heading">
        <div>
          <h2>Notice Verification Center</h2>
          <p className="muted">
            Verify discovered notices against official government sources before
            moving to editorial review.
          </p>
        </div>
      </div>

      {summary.data && (
        <div className="sl-facts-grid">
          <div>
            <span>Discovered</span>
            <strong>{summary.data.data.discovered_notices}</strong>
          </div>
          <div>
            <span>Pending verification</span>
            <strong>{summary.data.data.pending_verification}</strong>
          </div>
          <div>
            <span>Verified</span>
            <strong>{summary.data.data.verified_notices}</strong>
          </div>
          <div>
            <span>Duplicate warnings</span>
            <strong>{summary.data.data.duplicate_warnings}</strong>
          </div>
        </div>
      )}

      <div className="filter-controls">
        <label>
          Verification status
          <select
            value={statusFilter}
            onChange={(e) => setStatusFilter(e.target.value)}
          >
            <option value="">All statuses</option>
            <option value="pending">Pending</option>
            <option value="verified">Verified</option>
            <option value="partially_verified">Partially verified</option>
            <option value="not_verified">Not verified</option>
            <option value="rejected">Rejected</option>
          </select>
        </label>
        <label>
          Category
          <select
            value={categoryFilter}
            onChange={(e) => setCategoryFilter(e.target.value)}
          >
            <option value="">All categories</option>
            {categories.map(([slug, label]) => (
              <option key={slug} value={slug}>
                {label}
              </option>
            ))}
          </select>
        </label>
      </div>

      {selected && (
        <div className="feedback" role="region" aria-label="Verify notice">
          <h3>Verify: {selected.title}</h3>
          {selected.verification_status === "verified" && (
            <p>
              <strong>Verified at:</strong>{" "}
              {selected.verified_at &&
              !Number.isNaN(new Date(selected.verified_at).getTime())
                ? new Date(selected.verified_at).toLocaleString()
                : "Not recorded"}{" "}
              &middot; <strong>Verified by:</strong>{" "}
              {selected.verifier?.name ?? "Not available"}
            </p>
          )}
          <p>
            <strong>Discovered:</strong>{" "}
            {selected.discovered_at &&
            !Number.isNaN(new Date(selected.discovered_at).getTime())
              ? new Date(selected.discovered_at).toLocaleString()
              : "Not recorded"}{" "}
            &middot; <strong>Last seen on source:</strong>{" "}
            {selected.verification_evidence?.last_seen_at &&
            !Number.isNaN(
              new Date(selected.verification_evidence.last_seen_at).getTime(),
            )
              ? new Date(
                  selected.verification_evidence.last_seen_at,
                ).toLocaleString()
              : "Not recorded"}
          </p>
          <p>
            <strong>Discovery URL:</strong>{" "}
            <a
              href={selected.discovery_url}
              target="_blank"
              rel="noopener noreferrer"
            >
              {selected.discovery_url}
            </a>
          </p>
          {selected.verification_evidence?.is_expired === true && (
            <p className="admin-error" role="status">
              <span className="status-badge status-failed">Expired</span> This
              notice&apos;s closing date has passed according to extracted PDF
              evidence.
            </p>
          )}
          {selected.missing_fields && selected.missing_fields.length > 0 && (
            <p className="admin-error">
              Missing fields: {selected.missing_fields.join(", ")}
            </p>
          )}
          {selected.possible_duplicate_of_id && (
            <p className="admin-error">
              Possible duplicate of notice #{selected.possible_duplicate_of_id}
            </p>
          )}
          {verifyMutation.error && (
            <p className="admin-error" role="alert">
              {verifyMutation.error.message}
            </p>
          )}
          <form onSubmit={handleVerify} className="settings-form">
            <label>
              Decision
              <select
                name="verification_status"
                defaultValue={selected.verification_status}
              >
                <option value="verified">Verified (official source)</option>
                <option value="partially_verified">Partially verified</option>
                <option value="not_verified">Not verified</option>
                <option value="rejected">Rejected</option>
              </select>
            </label>
            <label>
              Official source name
              <input
                name="official_source_name"
                defaultValue={selected.official_source_name ?? ""}
                placeholder="e.g. UPSC Official"
              />
            </label>
            <label>
              Official HTTPS URL (required to verify)
              <input
                name="official_url"
                type="url"
                defaultValue={selected.official_url ?? ""}
                placeholder="https://upsc.gov.in/..."
              />
            </label>
            <label>
              Official PDF URL (optional)
              <input
                name="official_pdf_url"
                type="url"
                defaultValue={selected.official_pdf_url ?? ""}
              />
            </label>
            <label>
              Verification notes (required)
              <textarea
                name="verification_notes"
                required
                rows={3}
                defaultValue={selected.verification_notes ?? ""}
                placeholder="Record evidence checked on the official notification."
              />
            </label>
            <button disabled={verifyMutation.isPending}>
              {verifyMutation.isPending ? "Saving…" : "Save verification"}
            </button>{" "}
            <button
              type="button"
              className="secondary"
              onClick={() => setSelected(null)}
            >
              Close
            </button>
          </form>
        </div>
      )}

      {notices.isPending && <p role="status">Loading discovered notices…</p>}
      {notices.error && (
        <p className="admin-error" role="alert">
          {notices.error.message}
        </p>
      )}

      {notices.data && notices.data.data.length === 0 && (
        <p className="muted">No discovered notices match this filter.</p>
      )}

      {notices.data && notices.data.data.length > 0 && (
        <div className="table-scroll">
          <table>
            <thead>
              <tr>
                <th>Title &amp; Org</th>
                <th>Category</th>
                <th>Source</th>
                <th>Verification</th>
                <th>Draft</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              {notices.data.data.map((item) => (
                <tr key={item.id}>
                  <td>
                    <strong>{item.title}</strong>
                    <br />
                    <small>{item.organization ?? "Unknown organization"}</small>
                  </td>
                  <td>{item.category}</td>
                  <td>{item.source?.name ?? "—"}</td>
                  <td>
                    {item.verification_status}
                    {item.verification_evidence?.is_expired === true && (
                      <>
                        {" "}
                        <span className="status-badge status-failed">
                          Expired
                        </span>
                      </>
                    )}
                  </td>
                  <td>{item.content ? `${item.content.status} (#${item.content.id})` : "Not imported"}</td>
                  <td>
                    <button
                      type="button"
                      className="secondary"
                      onClick={() => setSelected(item)}
                    >
                      Verify
                    </button>{" "}
                    {!item.content && item.verification_status !== "rejected" && (
                      <button
                        type="button"
                        className="secondary"
                        disabled={draftMutation.isPending}
                        onClick={() => draftMutation.mutate(item.id)}
                      >
                        Create draft
                      </button>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </section>
  );
}
