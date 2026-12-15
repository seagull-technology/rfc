(function () {
    "use strict";

    document.addEventListener("DOMContentLoaded", function () {
        document.querySelectorAll("#form-wizard1").forEach(function (form) {
            // Nested fieldsets can group disabled legacy controls; only outer groups are steps.
            const fieldsets = Array.from(form.querySelectorAll("fieldset")).filter(function (fieldset) {
                return !fieldset.parentElement.closest("fieldset");
            });

            if (fieldsets.length === 0) {
                return;
            }

            const innerTabButtons = Array.from(fieldsets[0].querySelectorAll(".streamit-tabs [data-bs-toggle='pill']"));
            const innerTabPanes = innerTabButtons.map(function (button) {
                const target = button.getAttribute("data-bs-target");

                return target ? form.querySelector(target) : null;
            });
            const steps = [
                document.getElementById("step1"),
                document.getElementById("step2"),
            ];
            let currentFieldset = 0;
            const nextButtons = Array.from(form.querySelectorAll(".request-wizard-next"));
            const previousButtons = Array.from(form.querySelectorAll(".request-wizard-previous"));
            const pageValidationMessage = form.dataset.pageValidationMessage || "Please complete the required fields on this page.";

            const validationScopeForControl = function (control) {
                return control.closest(".tab-pane") || control.closest("fieldset") || form;
            };

            const validationSummaryForScope = function (scope) {
                let summary = scope.querySelector(":scope > [data-page-validation-summary]");

                if (summary) {
                    return summary;
                }

                summary = document.createElement("div");
                summary.className = "alert alert-danger text-start d-none";
                summary.setAttribute("role", "alert");
                summary.setAttribute("data-page-validation-summary", "");
                summary.textContent = pageValidationMessage;
                scope.prepend(summary);

                return summary;
            };

            const innerTabIsAvailable = function (index) {
                const button = innerTabButtons[index];
                const pane = innerTabPanes[index];

                return button
                    && pane
                    && ! button.classList.contains("d-none")
                    && ! pane.classList.contains("d-none");
            };

            const availableInnerTabIndexes = function () {
                return innerTabButtons
                    .map(function (_button, index) {
                        return index;
                    })
                    .filter(innerTabIsAvailable);
            };

            const nearestAvailableInnerTabIndex = function (index, direction) {
                const availableIndexes = availableInnerTabIndexes();

                if (availableIndexes.length === 0) {
                    return -1;
                }

                if (direction < 0) {
                    return availableIndexes
                        .slice()
                        .reverse()
                        .find(function (availableIndex) {
                            return availableIndex <= index;
                        }) ?? availableIndexes[0];
                }

                return availableIndexes.find(function (availableIndex) {
                    return availableIndex >= index;
                }) ?? availableIndexes[availableIndexes.length - 1];
            };

            const activeInnerTabIndex = function () {
                const activeIndex = innerTabButtons.findIndex(function (button) {
                    return button.classList.contains("active")
                        && innerTabIsAvailable(innerTabButtons.indexOf(button));
                });

                return activeIndex >= 0 ? activeIndex : nearestAvailableInnerTabIndex(0, 1);
            };

            const updateNavigationState = function () {
                const isAtFirstTab = currentFieldset === 0 && activeInnerTabIndex() === nearestAvailableInnerTabIndex(0, 1);

                previousButtons.forEach(function (button) {
                    button.disabled = isAtFirstTab;
                    button.classList.toggle("disabled", isAtFirstTab);
                });
            };

            const activateInnerTab = function (index) {
                if (innerTabButtons.length === 0) {
                    return;
                }

                const direction = index < activeInnerTabIndex() ? -1 : 1;
                const safeIndex = nearestAvailableInnerTabIndex(index, direction);

                if (safeIndex < 0) {
                    return;
                }

                innerTabButtons.forEach(function (button, buttonIndex) {
                    const isActive = buttonIndex === safeIndex;
                    const pane = innerTabPanes[buttonIndex];

                    button.classList.toggle("active", isActive);
                    button.setAttribute("aria-selected", isActive ? "true" : "false");

                    if (pane) {
                        pane.classList.toggle("active", isActive);
                        pane.classList.toggle("show", isActive);
                    }
                });

                updateNavigationState();
            };

            const showInvalidControl = function (control) {
                const tabPane = control.closest(".tab-pane");

                if (tabPane) {
                    const tabIndex = innerTabPanes.indexOf(tabPane);

                    if (tabIndex >= 0) {
                        activateInnerTab(tabIndex);
                    }
                }

                control.scrollIntoView({ behavior: "auto", block: "center" });

                if (typeof control.focus === "function") {
                    control.focus({ preventScroll: true });
                }
            };

            const controlIsInvalid = function (control) {
                return ! control.matches(":disabled")
                    && control.type !== "hidden"
                    && typeof control.checkValidity === "function"
                    && ! control.checkValidity();
            };

            const validateControls = function (controls) {
                const availableControls = controls.filter(function (control) {
                    return ! control.matches(":disabled") && control.type !== "hidden";
                });
                const invalidControls = availableControls.filter(controlIsInvalid);

                availableControls.forEach(function (control) {
                    const invalid = invalidControls.includes(control);

                    control.classList.toggle("is-invalid", invalid);
                    control.setAttribute("aria-invalid", invalid ? "true" : "false");
                });

                if (invalidControls.length > 0) {
                    const invalidControl = invalidControls[0];
                    validationSummaryForScope(validationScopeForControl(invalidControl)).classList.remove("d-none");
                    showInvalidControl(invalidControl);

                    return false;
                }

                Array.from(new Set(availableControls.map(validationScopeForControl))).forEach(function (scope) {
                    scope.querySelector(":scope > [data-page-validation-summary]")?.classList.add("d-none");
                });

                return true;
            };

            const currentStepControls = function () {
                if (currentFieldset === 0) {
                    const activePane = innerTabPanes[activeInnerTabIndex()];
                    const generalControls = Array.from(fieldsets[0].querySelectorAll("input, select, textarea"))
                        .filter(function (control) {
                            return ! control.closest(".tab-pane");
                        });
                    const activePaneControls = activePane
                        ? Array.from(activePane.querySelectorAll("input, select, textarea"))
                        : [];

                    return generalControls.concat(activePaneControls);
                }

                return Array.from(fieldsets[currentFieldset].querySelectorAll("input, select, textarea"));
            };

            const validateCurrentStep = function () {
                return validateControls(currentStepControls());
            };

            const validateGeneralStep = function () {
                return validateControls(Array.from(fieldsets[0].querySelectorAll("input, select, textarea")));
            };

            const scrollToWizardTop = function () {
                window.requestAnimationFrame(function () {
                    const top = form.getBoundingClientRect().top + window.pageYOffset - 24;

                    window.scrollTo({
                        top: Math.max(0, top),
                        behavior: "smooth",
                    });
                });
            };

            const setActiveStep = function (index) {
                steps.forEach(function (step, stepIndex) {
                    if (! step) {
                        return;
                    }

                    step.classList.toggle("active", stepIndex === index);
                    step.classList.toggle("done", stepIndex < index);

                    if (stepIndex > index) {
                        step.classList.remove("done");
                    }
                });
            };

            const closeAnnexDrawers = function () {
                form.querySelectorAll(".application-annex-offcanvas.show, .application-annex-offcanvas.showing").forEach(function (drawer) {
                    if (window.bootstrap?.Offcanvas) {
                        window.bootstrap.Offcanvas.getOrCreateInstance(drawer).hide();

                        return;
                    }

                    drawer.classList.remove("show", "showing");
                    drawer.setAttribute("aria-hidden", "true");
                });
            };

            const showFieldset = function (index, innerTabIndex) {
                currentFieldset = Math.max(0, Math.min(index, fieldsets.length - 1));

                if (currentFieldset === 1) {
                    closeAnnexDrawers();
                }

                fieldsets.forEach(function (fieldset, fieldsetIndex) {
                    fieldset.style.display = fieldsetIndex === currentFieldset ? "block" : "none";
                });

                setActiveStep(currentFieldset);

                if (currentFieldset === 0) {
                    activateInnerTab(typeof innerTabIndex === "number" ? innerTabIndex : activeInnerTabIndex());
                }

                updateNavigationState();
            };

            const goNext = function () {
                if (! validateCurrentStep()) {
                    return;
                }

                if (currentFieldset === 0 && innerTabButtons.length > 0) {
                    const activeIndex = activeInnerTabIndex();
                    const nextInnerTab = availableInnerTabIndexes().find(function (index) {
                        return index > activeIndex;
                    });

                    if (typeof nextInnerTab === "number") {
                        activateInnerTab(nextInnerTab);

                        return;
                    }
                }

                showFieldset(currentFieldset + 1);
                scrollToWizardTop();
            };

            const goPrevious = function () {
                if (currentFieldset === 0 && innerTabButtons.length > 0) {
                    const activeIndex = activeInnerTabIndex();
                    const previousInnerTab = availableInnerTabIndexes()
                        .slice()
                        .reverse()
                        .find(function (index) {
                            return index < activeIndex;
                        });

                    if (typeof previousInnerTab === "number") {
                        activateInnerTab(previousInnerTab);
                    }

                    return;
                }

                if (currentFieldset === 1 && innerTabButtons.length > 0) {
                    const availableIndexes = availableInnerTabIndexes();

                    showFieldset(0, availableIndexes[availableIndexes.length - 1]);

                    return;
                }

                showFieldset(currentFieldset - 1);
            };

            nextButtons.forEach(function (button) {
                button.addEventListener("click", function (event) {
                    event.preventDefault();
                    event.stopPropagation();
                    event.stopImmediatePropagation();
                    goNext();
                });
            });

            previousButtons.forEach(function (button) {
                button.addEventListener("click", function (event) {
                    event.preventDefault();
                    event.stopPropagation();
                    event.stopImmediatePropagation();
                    goPrevious();
                });
            });

            innerTabButtons.forEach(function (button, buttonIndex) {
                button.addEventListener("click", function (event) {
                    if (! innerTabIsAvailable(buttonIndex)) {
                        event.preventDefault();
                        event.stopPropagation();
                        event.stopImmediatePropagation();

                        return;
                    }

                    if (buttonIndex > activeInnerTabIndex() && ! validateCurrentStep()) {
                        event.preventDefault();
                        event.stopPropagation();
                        event.stopImmediatePropagation();

                        return;
                    }

                    activateInnerTab(buttonIndex);
                });
            });

            steps.forEach(function (step, stepIndex) {
                if (! step) {
                    return;
                }

                step.addEventListener("click", function () {
                    if (stepIndex > currentFieldset && ! validateGeneralStep()) {
                        return;
                    }

                    showFieldset(stepIndex, stepIndex === 0 ? activeInnerTabIndex() : undefined);
                });
            });

            ["input", "change"].forEach(function (eventName) {
                form.addEventListener(eventName, function (event) {
                    const control = event.target;

                    if (! control.matches("input, select, textarea")) {
                        return;
                    }

                    if (typeof control.checkValidity === "function" && control.checkValidity()) {
                        control.classList.remove("is-invalid");
                        control.setAttribute("aria-invalid", "false");
                    }

                    const scope = validationScopeForControl(control);
                    const scopeHasInvalidControl = Array.from(scope.querySelectorAll("input, select, textarea"))
                        .some(controlIsInvalid);

                    if (! scopeHasInvalidControl) {
                        scope.querySelector(":scope > [data-page-validation-summary]")?.classList.add("d-none");
                    }
                });
            });

            let serverErrorFields = [];

            try {
                const fields = JSON.parse(form.dataset.validationErrorFields || "[]");
                serverErrorFields = Array.isArray(fields) ? fields.filter(function (field) {
                    return typeof field === "string";
                }) : [];
            } catch (_error) {
                // An invalid hint must not stop the form's ordinary navigation.
            }

            const serverErrorControls = [];
            const availableServerControls = Array.from(form.querySelectorAll("input[name], select[name], textarea[name]"))
                .filter(function (control) {
                    return !control.matches(":disabled") && control.type !== "hidden" && !control.closest(".legacy-annex-inline");
                });

            serverErrorFields.forEach(function (field) {
                const matches = availableServerControls.filter(function (control) {
                    const name = control.name.replace(/\[([^\]]*)\]/g, ".$1").replace(/\.$/, "");

                    return name === field || name.startsWith(field + ".");
                });

                matches.forEach(function (control) {
                    control.classList.add("is-invalid");
                    control.setAttribute("aria-invalid", "true");
                    if (!serverErrorControls.includes(control)) {
                        serverErrorControls.push(control);
                    }
                });
            });

            const firstServerErrorControl = serverErrorControls[0];
            const serverErrorFieldset = firstServerErrorControl?.closest("fieldset");
            const requestedFieldset = serverErrorFieldset
                ? fieldsets.indexOf(serverErrorFieldset)
                : Number.parseInt(form.dataset.validationFocusFieldset || "0", 10);
            const requestedTabId = firstServerErrorControl?.closest(".tab-pane")?.id || form.dataset.validationFocusTab || "";
            const requestedTabIndex = requestedTabId
                ? innerTabButtons.findIndex(function (button) {
                    return button.getAttribute("data-bs-target") === "#" + requestedTabId;
                })
                : activeInnerTabIndex();

            showFieldset(
                Number.isNaN(requestedFieldset) ? 0 : requestedFieldset,
                requestedTabIndex >= 0 ? requestedTabIndex : activeInnerTabIndex()
            );

            const requestedDrawerId = firstServerErrorControl?.closest(".application-annex-offcanvas")?.id || form.dataset.validationFocusDrawer || "";

            serverErrorControls.forEach(function (control) {
                const drawer = control.closest(".application-annex-offcanvas");
                const row = drawer && form.querySelector('[data-requirement-target="' + CSS.escape(drawer.id) + '"]');

                row?.classList.add("table-danger");
            });

            if (requestedDrawerId) {
                window.requestAnimationFrame(function () {
                    const requirementRow = form.querySelector('[data-requirement-target="' + CSS.escape(requestedDrawerId) + '"]');

                    if (requirementRow) {
                        requirementRow.classList.add("table-danger");
                        requirementRow.scrollIntoView({ behavior: "auto", block: "center" });
                        requirementRow.querySelector("button")?.focus({ preventScroll: true });
                    }
                });
            } else if (firstServerErrorControl) {
                window.requestAnimationFrame(function () {
                    showInvalidControl(firstServerErrorControl);
                });
            }

            setupApprovalRoutePreview(form);
        });
    });

    const setupApprovalRoutePreview = function (form) {
        const preview = form.querySelector("[data-approval-route-preview]");

        if (! preview) {
            return;
        }

        const list = preview.querySelector("[data-approval-route-list]");
        const emptyState = preview.querySelector("[data-approval-route-empty]");
        const emptyLabel = preview.getAttribute("data-empty-label") || "";
        const unassignedLabel = preview.getAttribute("data-unassigned-label") || "";
        const statusLabel = preview.getAttribute("data-status-label") || "";
        let rules = [];

        try {
            rules = JSON.parse(preview.getAttribute("data-rules") || "[]");
        } catch (error) {
            rules = [];
        }

        const general = JSON.parse(preview.dataset.generalFlags || "[]");
        const render = function () {
            const selected = (name) => Array.from(form.elements.namedItem(name)?.selectedOptions || [], option => option.value).filter(Boolean);
            const nationalities = selected("project_nationalities[]");
            if (nationalities.some(code => code !== "jordanian")) nationalities.push("international");
            const flags = new Set(["all_productions"]);
            const sites = new Map();
            const governors = new Set();
            const support = new Map();
            const equipment = { classification: "category", shipping_method: "shipping_method", entry_point: "entry_point", customs_center: "entry_point" };
            for (const field of form.elements) {
                const name = field.name;
                if (!name || field.disabled || field.type === "file" || !field.value ||
                    (["checkbox", "radio"].includes(field.type) && !field.checked)) continue;
                const value = field.value;
                if (name === "work_content_summary_confirmed" && value !== "0") flags.add("work_content_confirmed");
                if ((name === "safety_guidelines_acknowledged" && value !== "0") || name === "safety_guidelines_notes") flags.add("safety_guidelines");
                if (/^cast_crew\[\d+\]\[(name|first_name|role|identity_number)\]$/.test(name)) flags.add("cast_crew");
                if (/^governmental_scenes\[/.test(name)) flags.add("governmental_scenes");
                if (/^airport_filming_/.test(name)) flags.add("airport_filming");
                if (name === "airport_filming_airport_name") flags.add("airport_filming_airport_" + value);
                if (/^filming_locations\[\d+\]\[(location_type|governorate|location_name)\]$/.test(name)) {
                    flags.add("filming_locations");
                    if (name.endsWith("[governorate]")) governors.add(value);
                    if (name.endsWith("[location_type]")) flags.add("location_type_" + value);
                }
                const site = name.match(/^filming_locations\[([^\]]+)\]\[(location_type|site_scopes)\](?:\[\])?$/);
                if (site) {
                    const prefix = site[2] === "site_scopes" ? "site_" : "location_type_";
                    const area = form.elements.namedItem("filming_locations[" + site[1] + "][governorate]")?.value;
                    if (!sites.has(area)) sites.set(area, new Set());
                    sites.get(area).add(prefix + value);
                    flags.add(prefix + value);
                }
                const row = name.match(/^imported_equipment\[[^\]]+\]\[(classification|shipping_method|entry_point|customs_center|name|description|item|serial_number|shipping_company_name|invoice_number|bill_of_lading_number|traveler_name)\]$/);
                if (row) {
                    flags.add("imported_equipment");
                    const group = form.elements.namedItem(name.replace(/\[[^\]]+\]$/, "[transport_group]"))?.value;
                    if (group === "shipping") flags.add("imported_equipment_shipping_method_shipping");
                    if (group === "traveler") flags.add("imported_equipment_shipping_method_luggage");
                    if (equipment[row[1]]) flags.add("imported_equipment_" + equipment[row[1]] + "_" + value);
                }
                if (/^equipment_travelers\[\d+\]\[(name|passport_number)\]$/.test(name)) flags.add("imported_equipment");
                if (name.endsWith("[special_requirements][]") || name.endsWith("[requirement]")) {
                    flags.add("special_location_requirements");
                    flags.add("special_requirement_" + value);
                    const authority = form.elements.namedItem(name.replace(/\[requirement\]$/, "[authority]"));
                    if (name.endsWith("[requirement]") && authority?.value && authority.selectedOptions?.length) {
                        const codes = { public_security: "public-security-directorate", military: "military-media-directorate" };
                        const code = codes[authority.value] || authority.value;
                        support.set(code, authority.selectedOptions[0].textContent.trim());
                        if (code === codes.public_security) flags.add("public_security_support");
                        if (code === codes.military) flags.add("military_support");
                    }
                }
            }
            if (flags.has("imported_equipment_shipping_method_luggage") && form.elements.namedItem("foreign_crew_luggage")?.value === "yes") {
                flags.add("foreign_crew_luggage");
            }
            const values = {
                project_nationalities: new Set(nationalities),
                work_categories: new Set(selected("work_category")),
                release_methods: new Set([form.elements.namedItem("release_method")?.value]),
                governorates: governors,
                annex_flags: flags,
            };
            const seen = new Set();
            const matches = [...rules].sort((a, b) =>
                Number(a.approval_code === "information_only") - Number(b.approval_code === "information_only")
            ).filter(function (rule) {
                const conditions = rule.conditions || {};
                let configured = false;
                for (const [key, actual] of Object.entries(values)) {
                    const wanted = conditions[key] || [];
                    if (!wanted.length) continue;
                    configured = true;
                    const present = (code) => {
                        if (key === "annex_flags" && conditions.governorates?.length && /^(location_type_|site_)/.test(code)) {
                            return conditions.governorates.some(area => sites.get(area)?.has(code));
                        }
                        return actual.has(code);
                    };
                    if (key === "annex_flags" && conditions.annex_match?.[0] === "all") {
                        if (!wanted.every(present)) return false;
                    } else {
                        const specific = key === "annex_flags" ? wanted.filter(flag => !general.includes(flag)) : wanted;
                        if (!(specific.length ? specific : wanted).some(present)) return false;
                    }
                }
                const key = rule.target_entity_code || rule.target_entity_id;
                if (!configured || seen.has(key) || (rule.approval_code === "information_only" && support.has(key))) return false;
                seen.add(key);
                return true;
            });
            support.forEach((label, code) => {
                if (!seen.has(code)) matches.push({target_entity_name: label});
            });

            if (list) {
                list.innerHTML = "";
            }

            if (matches.length === 0) {
                if (emptyState) {
                    emptyState.textContent = emptyLabel;
                    emptyState.classList.remove("d-none");
                }

                return;
            }

            if (emptyState) {
                emptyState.classList.add("d-none");
            }

            matches.forEach(function (rule) {
                const item = document.createElement("li");
                const target = rule.target_entity_name || unassignedLabel;

                item.className = "border rounded bg-white p-3 mb-2 d-flex justify-content-between align-items-start gap-3 flex-wrap";
                item.innerHTML = [
                    "<span>",
                    "<span class=\"fw-600 d-block\">" + escapeHtml(target) + "</span>",
                    "</span>",
                    "<span class=\"badge bg-primary\">" + escapeHtml(rule.approval_code === "information_only" ? preview.dataset.noticeLabel : statusLabel) + "</span>",
                ].join("");

                if (list) {
                    list.appendChild(item);
                }
            });
        };

        let timer;
        const schedule = () => {
            clearTimeout(timer);
            timer = setTimeout(render, 120);
        };
        form.addEventListener("change", schedule);
        form.addEventListener("input", schedule);
        form.addEventListener("click", schedule);
        if (window.jQuery) window.jQuery(form).on("change", "select", schedule);
        render();
    };

    const escapeHtml = function (value) {
        const wrapper = document.createElement("div");

        wrapper.textContent = String(value);

        return wrapper.innerHTML;
    };
})();
