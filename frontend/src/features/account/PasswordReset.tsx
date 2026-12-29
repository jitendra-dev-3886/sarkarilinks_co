import { useState, type FormEvent } from "react";
import { useMutation } from "@tanstack/react-query";
import { Link, useSearchParams } from "react-router-dom";
import { staffApi } from "../../api/session";

export function ForgotPassword() {
  const [message, setMessage] = useState<string | null>(null);
  const mutation = useMutation({
    mutationFn: (email: string) =>
      staffApi<{ message: string }>("/password/forgot", "POST", { email }),
    onSuccess: (res) => setMessage(res.message),
  });

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const email = String(new FormData(event.currentTarget).get("email") ?? "").trim();
    mutation.mutate(email);
  }

  return (
    <section className="login-panel panel">
      <span className="eyebrow">ACCOUNT RECOVERY</span>
      <h1>Forgot password</h1>
      <p>Enter your account email and we will send you a password reset link.</p>
      {message && (
        <p className="feedback" role="status">
          {message}
        </p>
      )}
      {mutation.error && (
        <p className="admin-error" role="alert">
          {mutation.error.message}
        </p>
      )}
      <form onSubmit={submit}>
        <label>
          Email address
          <input required name="email" type="email" autoComplete="email" />
        </label>
        <button disabled={mutation.isPending}>
          {mutation.isPending ? "Sending…" : "Send reset link"}
        </button>
      </form>
      <Link to="/login">← Back to staff sign in</Link>
    </section>
  );
}

export function ResetPassword() {
  const [params] = useSearchParams();
  const token = params.get("token") ?? "";
  const defaultEmail = params.get("email") ?? "";
  const [message, setMessage] = useState<string | null>(null);

  const mutation = useMutation({
    mutationFn: (body: {
      token: string;
      email: string;
      password: string;
      password_confirmation: string;
    }) => staffApi<{ message: string }>("/password/reset", "POST", body),
    onSuccess: (res) => setMessage(res.message),
  });

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    mutation.mutate({
      token,
      email: String(form.get("email") ?? "").trim(),
      password: String(form.get("password") ?? ""),
      password_confirmation: String(form.get("password_confirmation") ?? ""),
    });
  }

  return (
    <section className="login-panel panel">
      <span className="eyebrow">ACCOUNT RECOVERY</span>
      <h1>Reset password</h1>
      <p>Choose a new password with at least 10 characters.</p>
      {message && (
        <p className="feedback" role="status">
          {message} <Link to="/login">Sign in &rarr;</Link>
        </p>
      )}
      {mutation.error && (
        <p className="admin-error" role="alert">
          {mutation.error.message}
        </p>
      )}
      <form onSubmit={submit}>
        <label>
          Email address
          <input
            required
            name="email"
            type="email"
            defaultValue={defaultEmail}
            autoComplete="email"
          />
        </label>
        <label>
          New password
          <input
            required
            name="password"
            type="password"
            minLength={10}
            autoComplete="new-password"
          />
        </label>
        <label>
          Confirm new password
          <input
            required
            name="password_confirmation"
            type="password"
            minLength={10}
            autoComplete="new-password"
          />
        </label>
        <button disabled={mutation.isPending || !token}>
          {mutation.isPending ? "Resetting…" : "Reset password"}
        </button>
      </form>
      <Link to="/login">← Back to staff sign in</Link>
    </section>
  );
}
