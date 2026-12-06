// @vitest-environment happy-dom
import { describe, it, expect, vi } from "vitest";
import { mount } from "@vue/test-utils";
import ReceiptDetailsModal from "./ReceiptDetailsModal.vue";

const authState = {
  isAdmin: true,
  user: { id: "admin-1", name: "Admin User" },
};

vi.mock("@/stores/auth", () => ({
  useAuthStore: () => authState,
}));

describe("ReceiptDetailsModal — Action Button Sizing Guardrails", () => {
  it("renders decision buttons intrinsically without flex-1 and with justify-end", () => {
    const wrapper = mount(ReceiptDetailsModal, {
      props: {
        isOpen: true,
        receipt: {
          id: 99,
          status: "pending",
          vendor_name: "Office Depot",
          total_amount: 1200,
          vat_classification: "vat",
          user_id: "user-2",
        },
      },
      global: {
        stubs: {
          BaseReceiptDetailModal: {
            template: `<div><slot name="actions" /></div>`,
          },
        },
      },
    });

    const rejectBtn = wrapper.findAll("button").find((b) => b.text().includes("Reject"));
    const approveBtn = wrapper.findAll("button").find((b) => b.text().includes("Approve"));

    expect(rejectBtn).toBeDefined();
    expect(approveBtn).toBeDefined();

    expect(rejectBtn.classes()).not.toContain("flex-1");
    expect(approveBtn.classes()).not.toContain("flex-1");

    const container = rejectBtn.element.parentElement;
    expect(container.classList.contains("justify-end")).toBe(true);
  });

  it("renders VAT, discount fields, and review actions as read-only when parent reimbursement is needs_revision or revise", () => {
    for (const status of ["needs_revision", "revise"]) {
      const wrapper = mount(ReceiptDetailsModal, {
        props: {
          isOpen: true,
          reimbursementStatus: status,
          receipt: {
            id: 100,
            status: "pending",
            vendor_name: "Jollibee Foods Corporation",
            total_amount: 1850,
            vat_classification: "vat",
            discount_type: "none",
            discount_amount: 0,
            user_id: "user-2",
          },
        },
        global: {
          stubs: {
            BaseReceiptDetailModal: {
              template: `
                <div>
                  <slot name="vat-field" />
                  <slot name="discount-type-field" />
                  <slot name="discount-amount-field" />
                  <slot name="actions" />
                </div>
              `,
            },
          },
        },
      });

      expect(wrapper.findAll("select")).toHaveLength(0);
      expect(wrapper.findAll("input")).toHaveLength(0);
      expect(wrapper.findAll("button").find((b) => b.text().includes("Approve"))).toBeUndefined();
      expect(wrapper.findAll("button").find((b) => b.text().includes("Reject"))).toBeUndefined();
    }
  });

  it("renders VAT, discount type, and discount amount as read-only text (not select/input) for admins when reimbursement is pending, while keeping decision actions", () => {
    for (const status of ["pending", "submitted", "review"]) {
      const wrapper = mount(ReceiptDetailsModal, {
        props: {
          isOpen: true,
          reimbursementStatus: status,
          receipt: {
            id: 101,
            status: "pending",
            vendor_name: "Yamachan Japanese Restaurant",
            total_amount: 1306,
            vat_amount: 139.93,
            vat_classification: "vat",
            discount_type: "senior",
            discount_amount: 50,
            user_id: "user-2",
          },
        },
        global: {
          stubs: {
            BaseModal: {
              props: ["isOpen"],
              template: `<div v-if="isOpen"><slot /></div>`,
            },
            BaseReceiptImage: true,
            ImagePreviewModal: true,
            CmsSuggestVendorAction: true,
          },
        },
      });

      expect(wrapper.findAll("select")).toHaveLength(0);
      expect(wrapper.findAll("input")).toHaveLength(0);
      expect(wrapper.text()).toContain("Senior Citizen");
      expect(wrapper.text()).toContain("50.00");
      expect(wrapper.findAll("button").find((b) => b.text().includes("Approve"))).toBeDefined();
      expect(wrapper.findAll("button").find((b) => b.text().includes("Reject"))).toBeDefined();
    }
  });

  it("displays 'None' in Discount Type when discount_type is none", () => {
    const wrapper = mount(ReceiptDetailsModal, {
      props: {
        isOpen: true,
        reimbursementStatus: "pending",
        receipt: {
          id: 102,
          status: "pending",
          vendor_name: "Yamachan Japanese Restaurant",
          total_amount: 1306,
          vat_amount: 139.93,
          vat_classification: "vat",
          discount_type: "none",
          discount_amount: 0,
          user_id: "user-2",
        },
      },
      global: {
        stubs: {
          BaseModal: {
            props: ["isOpen"],
            template: `<div v-if="isOpen"><slot /></div>`,
          },
          BaseReceiptImage: true,
          ImagePreviewModal: true,
          CmsSuggestVendorAction: true,
        },
      },
    });

    expect(wrapper.findAll("select")).toHaveLength(0);
    expect(wrapper.findAll("input")).toHaveLength(0);
    expect(wrapper.text()).toContain("None");
  });
});
