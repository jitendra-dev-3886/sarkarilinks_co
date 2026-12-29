import { NewNotice } from "../../components/NoticeVisuals";
import Deadline from "../../components/Deadline";
import ChoiceSwitch from "../../components/ChoiceSwitch";
import { useEffect, useRef, useState } from "react";
import { useQueries } from "@tanstack/react-query";
import { Link, useNavigate } from "react-router-dom";
import { getJson, type Page } from "../../api/content";
import { BookmarkButton, useMemberSession } from "../account/Account";
import type { PortalTool } from "../tools/Tools";
import ReturnVisit from "./ReturnVisit";
import HomeHighlights from "./HomeHighlights";
import "./classic.css";

const sections = [
  ["results", "Results"],
  ["admit-cards", "Admit cards"],
  ["jobs", "Latest jobs"],
  ["admissions", "Admissions"],
  ["answer-keys", "Answer keys"],
  ["syllabus", "Syllabus"],
  ["certificate-verification", "Certificate verification"],
  ["schemes", "Government schemes"],
  ["scholarships", "Scholarships"],
] as const;

export default function ClassicHome({ tools }: { tools: PortalTool[] }) {
  const navigate = useNavigate(),
    session = useMemberSession();
  const [locale, setLocale] = useState("en"),
    [closing, setClosing] = useState(false);
  const liveTickerRef = useRef<HTMLDivElement>(null);
  const liveTickerPaused = useRef(false);
  useEffect(() => {
    const node = liveTickerRef.current;
    if (!node || window.matchMedia("(prefers-reduced-motion: reduce)").matches) {
      return;
    }
    let frame = 0;
    let previous = performance.now();
    const tick = (now: number) => {
      const end = node.scrollWidth - node.clientWidth;
      if (!liveTickerPaused.current && end > 1) {
        node.scrollLeft =
          node.scrollLeft >= end - 1
            ? 0
            : node.scrollLeft + Math.min(now - previous, 50) * 0.035;
      }
      previous = now;
      frame = requestAnimationFrame(tick);
    };
    frame = requestAnimationFrame(tick);
    return () => cancelAnimationFrame(frame);
  }, []);
  const queries = useQueries({
    queries: sections.map(([type]) => ({
      queryKey: ["classic-notices", type, locale, type === "jobs" && closing],
      queryFn: ({ signal }: { signal: AbortSignal }) =>
        getJson<Page>(
          `/content?type=${type}&locale=${locale}&sort=${type === "jobs" && closing ? "closing-soon" : "newest"}&per_page=10`,
          signal,
        ),
      staleTime: 60_000,
    })),
  });
  const refreshing = queries.some((query) => query.isFetching);
  return (
    <div className="classic-home compact-cards">
      {session.data?.data?.roles.includes("administrator") &&
        session.data.data.permissions.includes("settings.manage") && (
          <div className="home-admin-actions">
            <Link to="/admin?tab=appearance">Customize homepage</Link>
          </div>
        )}
      <div className="sl-ticker" role="region" aria-label="Live updates">
        <span className="sl-ticker-badge">Live</span>
        <div
          className="sl-ticker-links"
          ref={liveTickerRef}
          onMouseEnter={() => { liveTickerPaused.current = true; }}
          onMouseLeave={() => { liveTickerPaused.current = false; }}
        >
          <div className="sl-ticker-track">
            {queries
              .flatMap((q) => q.data?.data ?? [])
              .sort((a, b) => new Date(b.published_at).getTime() - new Date(a.published_at).getTime())
              .slice(0, 8)
              .map((item) => (
                <Link
                  key={item.id}
                  to={`/${item.type}/${item.slug}?locale=${item.locale}`}
                >
                  {item.title} &rarr;
                </Link>
              ))}
            {queries.every((q) => !q.data?.data?.length) && (
              <span>
                Browse verified Latest Jobs, Results, Admit Cards, Answer Keys &amp;
                Syllabus updates.
              </span>
            )}
          </div>
        </div>
      </div>
      <section
        className="classic-masthead notice-desk"
        aria-labelledby="notice-desk-title"
      >
        <div className="notice-desk-heading">
          <span className="eyebrow">THE NOTICE DESK</span>
          <h1 id="notice-desk-title">
            Government Jobs, Results &amp; Admit Cards
          </h1>
          <p>Find your next opportunity. Stay ready for your next exam.</p>
        </div>
        <form
          role="search"
          className="classic-search"
          onSubmit={(event) => {
            event.preventDefault();
            navigate(
              `/search?q=${encodeURIComponent(String(new FormData(event.currentTarget).get("q") ?? "").trim())}`,
            );
          }}
        >
          <label className="sr-only" htmlFor="classic-search">
            Search jobs and updates
          </label>
          <input
            id="classic-search"
            name="q"
            maxLength={150}
            placeholder="Search jobs, exams, results..."
          />
          <button aria-label="Search notices">
            <svg
              width="20"
              height="20"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              strokeWidth="2"
              aria-hidden="true"
            >
              <circle cx="10.5" cy="10.5" r="6.5" />
              <path d="m16 16 5 5" />
            </svg>
          </button>
        </form>
      </section>
      <HomeHighlights locale={locale} />

      <section className="sl-quick-grid" aria-label="Featured quick links">
        {[
          { label: "UPSC Civil Services / Exams", to: "/search?q=UPSC", tone: "q-red" },
          { label: "SSC CGL, CHSL & MTS", to: "/search?q=SSC", tone: "q-blue" },
          { label: "Railway RRB NTPC & Group D", to: "/search?q=RRB", tone: "q-green" },
          { label: "IBPS PO, Clerk & Banking", to: "/search?q=IBPS", tone: "q-orange" },
          { label: "UPSSSC PET & State Jobs", to: "/search?q=UPSSSC", tone: "q-purple" },
          { label: "BPSC & Bihar Recruitment", to: "/search?q=BPSC", tone: "q-teal" },
          { label: "Latest Admit Cards 2026", to: "/admit-cards", tone: "q-navy" },
          { label: "Latest Exam Results 2026", to: "/results", tone: "q-amber" },
        ].map((card) => (
          <Link key={card.label} to={card.to} className={`sl-quick-card ${card.tone}`}>
            <span>{card.label}</span>
            <small aria-hidden="true">View updates &rarr;</small>
          </Link>
        ))}
      </section>

      <nav
        className="sl-discovery-row"
        aria-label="Browse by qualification"
      >
        <strong>By qualification</strong>
        {["10th Pass", "12th Pass", "Graduate", "ITI / Diploma", "B.Tech / Engineering", "Teaching / B.Ed"].map(
          (qual) => (
            <Link key={qual} to={`/search?q=${encodeURIComponent(qual)}`}>
              {qual}
            </Link>
          ),
        )}
      </nav>
      <nav
        className="government-organizations"
        aria-label="Browse organizations"
      >
        <strong>Browse by exam</strong>
        {["UPSC", "SSC", "Railway RRB", "IBPS", "UPSSSC", "BPSC"].map(
          (name) => (
            <Link key={name} to={`/search?q=${encodeURIComponent(name)}`}>
              {name}
            </Link>
          ),
        )}
      </nav>
      <div className="classic-controls">
        <div className="home-language">
          <span aria-hidden="true">Notice language</span>
          <ChoiceSwitch
            label="Notice language"
            value={locale}
            onChange={(value) => setLocale(value)}
            options={[
              ["en", "English"],
              ["hi", "Hindi"],
            ]}
          />
        </div>
        <button
          className="secondary"
          disabled={refreshing}
          onClick={() => queries.forEach((query) => void query.refetch())}
        >
          {refreshing ? "Checking updates..." : "Refresh notices"}
        </button>
        <Link to="/account?tab=saved">My saved jobs</Link>
      </div>
      <div className="classic-columns">
        {sections.map(([type, title], index) => {
          const query = queries[index];
          return (
            <section
              className={`classic-column col-${type}`}
              key={type}
              aria-labelledby={`classic-${type}`}
            >
              <h2 id={`classic-${type}`}>
                <Link to={`/${type}?locale=${locale}`}>{title}</Link>
              </h2>
              {type === "jobs" && (
                <div className="home-job-tabs">
                  <button
                    aria-pressed={!closing}
                    onClick={() => setClosing(false)}
                  >
                    Latest jobs
                  </button>
                  <button
                    aria-pressed={closing}
                    onClick={() => setClosing(true)}
                  >
                    Closing soon
                  </button>
                </div>
              )}
              {query.isPending && (
                <p role="status">Loading {title.toLowerCase()}...</p>
              )}
              {query.error && (
                <p role="alert">
                  Could not load notices.{" "}
                  <button
                    className="text-button"
                    onClick={() => void query.refetch()}
                  >
                    Try again
                  </button>
                </p>
              )}
              {query.data?.data.length === 0 && (
                <p>
                  {type === "jobs" && closing
                    ? "No upcoming deadlines right now."
                    : `No published ${title.toLowerCase()} in ${locale === "hi" ? "Hindi" : "English"} yet.`}
                </p>
              )}
              <ul>
                {query.data?.data.map((item) => (
                  <li key={item.id}>
                    <NewNotice published={item.published_at} />
                    <Link
                      lang={item.locale}
                      to={`/${item.type}/${item.slug}?locale=${item.locale}`}
                    >
                      {item.title}
                    </Link>
                    <small>
                      {item.organization} &middot;{" "}
                      {new Date(item.published_at).toLocaleDateString("en-IN", {
                        day: "numeric",
                        month: "short",
                        timeZone: "Asia/Kolkata",
                      })}
                    </small>
                    {type === "jobs" && item.closing_date && (
                      <Deadline value={item.closing_date} />
                    )}
                    {type === "jobs" && <BookmarkButton content={item} />}
                  </li>
                ))}
              </ul>
              <Link
                className="classic-view-all"
                to={`/${type}?locale=${locale}`}
              >
                View all {title.toLowerCase()} &rarr;
              </Link>
            </section>
          );
        })}
      </div>
      <ReturnVisit tools={tools} />
    </div>
  );
}
