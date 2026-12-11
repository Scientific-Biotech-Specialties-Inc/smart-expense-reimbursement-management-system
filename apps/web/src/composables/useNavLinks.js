import {
  LayoutDashboard,
  Receipt,
  Wallet,
  FilePieChart,
  FileCheck,
  Banknote,
  ShieldAlert,
  ShieldCheck,
  Users,
  ScrollText,
} from "lucide-vue-next";

const base = [
  { name: "Dashboard", to: "/dashboard", icon: LayoutDashboard },
  { name: "Reimbursements", to: "/reimbursements", icon: Receipt },
  { name: "Cash Advances", to: "/cash-advances", icon: Wallet },
  { name: "Payout", to: "/payout", icon: Banknote },
  { name: "Liquidations", to: "/liquidations", icon: FilePieChart },
];

const employee = [
  { name: "My Expense", to: "/my-expense", icon: FileCheck },
  { name: "Penalties", to: "/penalties", icon: ShieldAlert },
];

const admin = [
  { divider: true },
  { header: "Administration" },
  { name: "Penalty Management", to: "/admin/penalties", icon: ShieldCheck },
  { name: "Employee Overview", to: "/admin/employees", icon: Users },
];

const auditLink = { name: "Audit Log", to: "/admin/audit", icon: ScrollText };
const ownAuditLink = { name: "Audit Log", to: "/my-audit-log", icon: ScrollText };

export function buildNavLinks(isAdmin = false, canViewAudit = false) {
  const links = [...base, ...employee];
  if (isAdmin) {
    links.push(...admin);
    if (canViewAudit) links.push(auditLink);
  } else if (canViewAudit) {
    links.push({ divider: true });
    links.push({ header: "Compliance" });
    links.push(auditLink);
  } else {
    links.push(ownAuditLink);
  }
  return links;
}
