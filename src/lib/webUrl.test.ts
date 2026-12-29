import { describe, expect, it } from "vitest";
import {
  DEFAULT_WEB_URL,
  isLegacyLocalWebUrl,
  resolveLinkOrigin,
  resolveWebUrl,
  webUrl,
} from "./webUrl";

describe("webUrl", () => {
  it("defaults to the live production site", () => {
    expect(DEFAULT_WEB_URL).toBe("https://letsmarknow.riseup-asia.co");
    expect(resolveWebUrl(undefined)).toBe("https://letsmarknow.riseup-asia.co");
    expect(resolveWebUrl("  ")).toBe("https://letsmarknow.riseup-asia.co");
  });

  it("honours a VITE_WEB_URL override and trims trailing slashes", () => {
    expect(resolveWebUrl("http://localhost:5173/")).toBe("http://localhost:5173");
  });

  it("builds absolute web paths", () => {
    expect(webUrl("/web/account")).toBe("https://letsmarknow.riseup-asia.co/web/account");
    expect(webUrl("web/app")).toBe("https://letsmarknow.riseup-asia.co/web/app");
  });

  it("uses the page origin on web, production origin in the extension", () => {
    expect(
      resolveLinkOrigin({ protocol: "https:", origin: "https://letsmarknow.riseup-asia.co" })
    ).toBe("https://letsmarknow.riseup-asia.co");
    expect(
      resolveLinkOrigin({ protocol: "chrome-extension:", origin: "chrome-extension://abc" })
    ).toBe("https://letsmarknow.riseup-asia.co");
    expect(
      resolveLinkOrigin({ protocol: "file:", origin: "null" })
    ).toBe("https://letsmarknow.riseup-asia.co");
  });

  it("detects legacy localhost web URLs for migration", () => {
    expect(isLegacyLocalWebUrl("http://localhost:5173")).toBe(true);
    expect(isLegacyLocalWebUrl("http://127.0.0.1:5173/web")).toBe(true);
    expect(isLegacyLocalWebUrl("https://letsmarknow.riseup-asia.co")).toBe(false);
    expect(isLegacyLocalWebUrl(undefined)).toBe(false);
  });
});
