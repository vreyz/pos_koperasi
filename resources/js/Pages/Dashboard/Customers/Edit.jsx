import React from "react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import CustomerForm from "@/Components/CustomerForm";

export default function Edit(props) {
    return <CustomerForm {...props} />;
}

Edit.layout = (page) => <DashboardLayout children={page} />;
