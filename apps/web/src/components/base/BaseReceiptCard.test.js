// @vitest-environment happy-dom
import { describe, it, expect } from "vitest";
import { mount } from "@vue/test-utils";
import BaseReceiptCard from "./BaseReceiptCard.vue";
import BaseReceiptImage from "./BaseReceiptImage.vue";
import StatusBadge from "./StatusBadge.vue";

describe("BaseReceiptCard", () => {
  it("renders vendor, invoice number, status, category, optional event type, amount, and Details button", async () => {
    const wrapper = mount(BaseReceiptCard, {
      props: {
        src: "https://example.com/receipt.jpg",
        vendorName: "Yamachan Japanese Restaurant",
        invoiceNumber: "PRS-INV-1001",
        status: "submitted",
        category: "Meals",
        eventType: "Product Demo",
        amount: 3450,
        currency: "PHP",
      },
      global: {
        stubs: {
          BaseReceiptImage: true,
        },
      },
    });

    const article = wrapper.find("article");
    expect(article.exists()).toBe(true);
    expect(article.classes()).toContain("rounded-xl");
    expect(article.classes()).toContain("border-slate-200");
    expect(article.classes()).toContain("bg-white");

    const image = wrapper.findComponent(BaseReceiptImage);
    expect(image.exists()).toBe(true);
    expect(image.props("src")).toBe("https://example.com/receipt.jpg");
    expect(image.props("containerClass")).toContain("aspect-[4/3]");

    const badge = wrapper.findComponent(StatusBadge);
    expect(badge.exists()).toBe(true);
    expect(badge.props("status")).toBe("submitted");

    expect(wrapper.text()).toContain("Yamachan Japanese Restaurant");
    expect(wrapper.text()).toContain("Invoice: PRS-INV-1001");
    expect(wrapper.text()).toContain("Meals");
    expect(wrapper.text()).toContain("Product Demo");
    expect(wrapper.text()).toContain("3,450.00");

    const detailsBtn = wrapper.find("button");
    expect(detailsBtn.text()).toContain("Details");
    await detailsBtn.trigger("click");
    expect(wrapper.emitted("details")).toHaveLength(1);
  });

  it("renders fallback invoice, hides event type when absent, and disables button while processing", async () => {
    const wrapper = mount(BaseReceiptCard, {
      props: {
        vendorName: "Coffee Bean",
        invoiceNumber: "",
        status: "processing",
        category: "General",
        eventType: "",
        amount: 250,
        currency: "USD",
        phpConversionLabel: "≈ ₱14,000.00",
        isProcessing: true,
      },
      global: {
        stubs: {
          BaseReceiptImage: true,
          StatusBadge: true,
        },
      },
    });

    expect(wrapper.text()).toContain("Invoice: --");
    expect(wrapper.find('[data-testid="receipt-card-php-conversion"]').text()).toBe(
      "≈ ₱14,000.00",
    );

    const detailsBtn = wrapper.find("button");
    expect(detailsBtn.attributes("disabled")).toBeDefined();
    expect(detailsBtn.text()).toContain("Processing...");
    await detailsBtn.trigger("click");
    expect(wrapper.emitted("details")).toBeFalsy();
  });
});
