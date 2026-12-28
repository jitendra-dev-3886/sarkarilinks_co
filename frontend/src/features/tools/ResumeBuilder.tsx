import ChoiceSwitch from "../../components/ChoiceSwitch";
import { useState } from "react";
import { useMutation, useQuery } from "@tanstack/react-query";
import { Link } from "react-router-dom";
import { staffApi } from "../../api/session";
import { useMemberSession } from "../account/Account";
import { extractText } from "./browser-tools";

interface Resume {
  template: string;
  name: string;
  headline: string;
  email: string;
  phone: string;
  location: string;
  summary: string;
  experience: string;
  education: string;
  skills: string;
  certifications: string;
  projects: string;
  achievements: string;
}
const blank: Resume = {
  template: "modern",
  name: "",
  headline: "",
  email: "",
  phone: "",
  location: "",
  summary: "",
  experience: "",
  education: "",
  skills: "",
  certifications: "",
  projects: "",
  achievements: "",
};
export default function ResumeBuilder() {
  const [document, setDocument] = useState<Resume>(blank),
    [imported, setImported] = useState(""),
    [status, setStatus] = useState(""),
    [busy, setBusy] = useState(false),
    [error, setError] = useState("");
  const [font, setFont] = useState("sans-serif"),
    [spacing, setSpacing] = useState("1.6");
  const [jobDescription, setJobDescription] = useState("");
  const keywords = [
    ...new Set(
      (jobDescription.toLowerCase().match(/[a-z][a-z+#.]{2,}/g) ?? []).filter(
        (word) =>
          ![
            "the",
            "and",
            "with",
            "for",
            "you",
            "your",
            "our",
            "are",
            "will",
            "have",
            "from",
            "this",
            "that",
            "work",
            "team",
          ].includes(word),
      ),
    ),
  ].slice(0, 60);
  const resumeText = Object.values(document).join(" ").toLowerCase();
  const missing = keywords.filter((word) => !resumeText.includes(word));
  const session = useMemberSession();
  const saved = useQuery({
    queryKey: ["member-resume"],
    queryFn: () => staffApi<{ data: Resume | null }>("/account/resume"),
    enabled: !!session.data?.data,
  });
  const save = useMutation({
    mutationFn: () => staffApi("/account/resume", "PUT", { document }),
    onSuccess: () => {
      void saved.refetch();
    },
  });
  const remove = useMutation({
    mutationFn: () => staffApi("/account/resume", "DELETE"),
    onSuccess: () => {
      void saved.refetch();
    },
  });
  function change(field: keyof Resume, value: string) {
    setDocument((current) => ({ ...current, [field]: value }));
    save.reset();
  }
  return (
    <div className="resume-layout">
      <div className="resume-editor panel">
        <div className="tool-panel-heading">
          <span className="tool-step" aria-hidden="true">
            01
          </span>
          <div>
            <h2>Build your resume</h2>
            <p>Add your details and review the live preview.</p>
          </div>
        </div>
        <details className="resume-import">
          <summary>
            Import an existing resume <span>Optional</span>
          </summary>
          <h2>Start with what you have</h2>
          <p>
            Import a PDF or photo with English/Hindi OCR, or fill in your
            details below. Files stay on your device.
          </p>
          <label>
            Import existing résumé
            <input
              type="file"
              accept=".pdf,.jpg,.jpeg,.png,.webp"
              disabled={busy}
              onChange={async (e) => {
                const file = e.target.files?.[0];
                if (!file) return;
                setBusy(true);
                setError("");
                setImported("");
                try {
                  const value = await extractText(file, setStatus);
                  setImported(value);
                  setStatus(
                    value.trim()
                      ? "Text extracted. Review it before applying details."
                      : "No readable text found. Try a clearer file.",
                  );
                } catch (caught) {
                  setError(
                    caught instanceof Error
                      ? caught.message
                      : "Could not read this file.",
                  );
                  setStatus("");
                } finally {
                  setBusy(false);
                }
              }}
            />
          </label>
          <small>Up to 10 MB · 10 PDF pages · 20 megapixels</small>
          {status && <p role="status">{status}</p>}
          {error && <p role="alert">{error}</p>}
          {imported && (
            <>
              <label>
                Review extracted text
                <textarea
                  value={imported}
                  onChange={(e) => setImported(e.target.value)}
                  rows={7}
                />
              </label>
              <button
                type="button"
                className="secondary"
                onClick={() => {
                  const email =
                      imported.match(/[\w.+-]+@[\w.-]+\.[A-Za-z]{2,}/)?.[0] ??
                      "",
                    phone =
                      imported
                        .match(/(?:\+\d{1,3}[ -]?)?(?:\d[ -]?){10,12}/)?.[0]
                        ?.trim() ?? "";
                  setDocument((current) => ({
                    ...current,
                    name:
                      current.name ||
                      imported
                        .split("\n")
                        .find((line) => line.trim())
                        ?.trim()
                        .slice(0, 150) ||
                      "",
                    email: current.email || email,
                    phone: current.phone || phone,
                  }));
                  setStatus(
                    "Filled empty name, email and phone fields. Review them, then copy relevant sections from the text.",
                  );
                  save.reset();
                }}
              >
                Fill empty contact details
              </button>
            </>
          )}
        </details>
        <form
          onSubmit={(e) => {
            e.preventDefault();
            save.mutate();
          }}
        >
          <fieldset className="resume-field-group">
            <legend>Template &amp; personal details</legend>
            <ChoiceSwitch
              label="Template"
              value={document.template}
              onChange={(value) => change("template", value)}
              options={[
                ["modern", "Modern"],
                ["classic", "Classic"],
                ["minimal", "Minimal"],
              ]}
            />
            {(["name", "headline", "email", "phone", "location"] as const).map(
              (field) => (
                <label key={field}>
                  {field === "name" ? "Full name" : field}
                  <input
                    type={field === "email" ? "email" : "text"}
                    required={field === "name"}
                    value={document[field]}
                    maxLength={
                      field === "name"
                        ? 150
                        : field === "phone"
                          ? 50
                          : field === "email"
                            ? 255
                            : 200
                    }
                    onChange={(e) => change(field, e.target.value)}
                  />
                </label>
              ),
            )}
          </fieldset>
          <fieldset className="resume-field-group">
            <legend>Experience &amp; qualifications</legend>
            {(
              [
                "summary",
                "experience",
                "education",
                "skills",
                "certifications",
                "projects",
                "achievements",
              ] as const
            ).map((field) => (
              <label key={field}>
                {field}
                <textarea
                  rows={field === "experience" ? 6 : 3}
                  value={document[field]}
                  maxLength={
                    field === "experience"
                      ? 10000
                      : field === "education"
                        ? 5000
                        : 3000
                  }
                  onChange={(e) => change(field, e.target.value)}
                  placeholder={
                    field === "experience"
                      ? "Job title · Organization · Dates\nDescribe your contribution and achievements."
                      : undefined
                  }
                />
              </label>
            ))}
          </fieldset>
          <div className="resume-save-panel">
            {session.data?.data ? (
              <>
                <p>
                  Saving uploads these fields to your private account. The
                  imported file is never uploaded.
                </p>
                <div className="action-row">
                  <button disabled={save.isPending}>Save to my account</button>
                  {saved.data?.data && (
                    <button
                      className="secondary"
                      type="button"
                      onClick={() => {
                        setDocument(
                          Object.fromEntries(
                            Object.entries(blank).map(([key, fallback]) => [
                              key,
                              saved.data?.data?.[key as keyof Resume] ??
                                fallback,
                            ]),
                          ) as unknown as Resume,
                        );
                        save.reset();
                      }}
                    >
                      Load saved résumé
                    </button>
                  )}
                </div>
                {saved.data?.data && (
                  <button
                    type="button"
                    className="text-button"
                    disabled={remove.isPending}
                    onClick={() => {
                      if (
                        window.confirm(
                          "Delete the résumé saved in your account? Your current editor remains open.",
                        )
                      )
                        remove.mutate();
                    }}
                  >
                    Delete saved résumé
                  </button>
                )}
              </>
            ) : (
              <p>
                <Link to="/account/login">Sign in</Link> to save your résumé to
                an account. You can export without signing in.
              </p>
            )}
            {save.isSuccess && (
              <p role="status">Résumé saved to your account.</p>
            )}
            {remove.isSuccess && <p role="status">Saved résumé deleted.</p>}
            {(save.error || remove.error || saved.error) && (
              <p role="alert">
                {(save.error || remove.error || saved.error)?.message}
              </p>
            )}
          </div>
        </form>
      </div>
      <div className="resume-preview-wrap">
        <div className="resume-preview-actions">
          <div>
            <span className="eyebrow">LIVE PREVIEW</span>
            <h2>Your resume</h2>
          </div>
          <button
            disabled={!document.name.trim()}
            onClick={() => window.print()}
          >
            Print / save PDF
          </button>
        </div>
        <div className="resume-preview-settings">
          <div className="resume-display-controls action-row">
            <ChoiceSwitch
              label="Preview font"
              value={font}
              onChange={setFont}
              options={[
                ["sans-serif", "System"],
                ["Georgia, serif", "Georgia"],
                ["Arial, sans-serif", "Arial"],
              ]}
            />
            <ChoiceSwitch
              label="Line spacing"
              value={spacing}
              onChange={setSpacing}
              options={[
                ["1.4", "Compact"],
                ["1.6", "Standard"],
                ["1.9", "Relaxed"],
              ]}
            />
          </div>
          <p className="resume-preview-note">
            Preview updates as you type. Add your name to enable PDF export.
          </p>
        </div>
        <article
          style={{ fontFamily: font }}
          className={`resume-paper resume-${document.template}`}
        >
          <header>
            <h1>{document.name || "Your name"}</h1>
            <p className="resume-headline">
              {document.headline || "Your professional headline"}
            </p>
            <p className="resume-contact">
              {[document.email, document.phone, document.location]
                .filter(Boolean)
                .join(" · ") || "Email · Phone · Location"}
            </p>
          </header>
          {(
            [
              "summary",
              "experience",
              "education",
              "skills",
              "certifications",
              "projects",
              "achievements",
            ] as const
          ).map(
            (field) =>
              document[field] && (
                <section key={field}>
                  <h2>{field === "summary" ? "Profile" : field}</h2>
                  <p style={{ lineHeight: spacing }}>{document[field]}</p>
                </section>
              ),
          )}
          {!document.summary && !document.experience && (
            <p className="resume-placeholder">
              Add your experience, education and skills to bring your résumé to
              life.
            </p>
          )}
        </article>
        <section className="resume-keywords panel">
          <h2>Job description keyword check</h2>
          <p>
            Compare words locally. This is a simple text comparison, not an ATS
            score or AI assessment. Add only skills and experience you actually
            have.
          </p>
          <label>
            Job description
            <textarea
              rows={5}
              maxLength={15000}
              value={jobDescription}
              onChange={(e) => setJobDescription(e.target.value)}
            />
          </label>
          {keywords.length > 0 && (
            <p role="status">
              {missing.length
                ? `Words to review: ${missing.join(", ")}`
                : "All extracted words appear in your résumé. Check relevance and readability before applying."}
            </p>
          )}
        </section>
        <p className="print-hint">
          Choose “Save as PDF” in the print dialog. Use A4, enable background
          graphics, and turn off browser headers and footers. Your editor is not
          saved until you choose Save to my account.
        </p>
      </div>
    </div>
  );
}
