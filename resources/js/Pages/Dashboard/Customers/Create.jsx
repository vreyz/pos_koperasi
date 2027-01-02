import React from "react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import CustomerForm from "@/Components/CustomerForm";

export default function Create(props) {
    return <CustomerForm {...props} />;
}

Create.layout = (page) => <DashboardLayout children={page} />;
