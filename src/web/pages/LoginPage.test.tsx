import { render, screen } from "@testing-library/react";
import { MemoryRouter } from "react-router-dom";
import { afterEach, describe, expect, it } from "vitest";

import LoginPage from "./LoginPage";

describe("LoginPage demo prefill", () => {
  afterEach(() => {
    delete (window as unknown as { __LMN_DEMO__?: unknown }).__LMN_DEMO__;
  });

  it("prefills email/password and shows the amber note when Laravel injects __LMN_DEMO__", () => {
    (window as unknown as { __LMN_DEMO__: { email: string; password: string } }).__LMN_DEMO__ = {
      email: "demo@example.com",
      password: "demo-password",
    };

    render(
      <MemoryRouter>
        <LoginPage />
      </MemoryRouter>
    );

    expect(screen.getByDisplayValue("demo@example.com")).toBeInTheDocument();
    expect(screen.getByDisplayValue("demo-password")).toBeInTheDocument();
    expect(screen.getByText(/Demo account prefilled for easy login/i)).toBeInTheDocument();
  });

  it("stays blank with no note when __LMN_DEMO__ is absent", () => {
    render(
      <MemoryRouter>
        <LoginPage />
      </MemoryRouter>
    );

    expect(screen.getByPlaceholderText("you@example.com")).toHaveValue("");
    expect(screen.queryByText(/Demo account prefilled/i)).not.toBeInTheDocument();
  });
});
