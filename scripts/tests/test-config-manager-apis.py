#!/usr/bin/env python3
"""
ACR-Claw — config-manager.py project group (apis[]) helpers.

Covers default_api_base, place_project, move_project, merge_same_base without
touching any real config file.
"""
import copy
import importlib.util
import os
import sys

CM_PATH = os.path.normpath(os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "config-manager.py"))
PASS = 0
FAIL = 0


def ok(cond, label, extra=""):
    global PASS, FAIL
    if cond:
        PASS += 1
        print("  \033[32m✓\033[0m " + label)
    else:
        FAIL += 1
        print("  \033[31m✗\033[0m " + label + (" — " + extra if extra else ""))


spec = importlib.util.spec_from_file_location("config_manager", CM_PATH)
cm = importlib.util.module_from_spec(spec)
spec.loader.exec_module(cm)

ESKI = "https://old.example.com/api/dev"
CLAW = "http://localhost:8080/api/dev"


def ornek():
    return [
        {"api_base": ESKI, "projects": [{"name": "legacy-web", "enabled": False}]},
        {"api_base": CLAW, "projects": [{"name": "demo-shop"}, {"name": "demo-api"}]},
    ]


print("=== config-manager.py proje grubu yardımcıları ===")

ok(cm.default_api_base(ornek()) == CLAW, "ilk grup eski adresteyken bile yeni proje claw adresiyle gelir")
ok(cm.default_api_base([]) == CLAW, "liste boşken claw adresi")

apis = cm.place_project(ornek(), {"name": "Billing App"}, CLAW)
ok([p["name"] for p in apis[1]["projects"]] == ["demo-shop", "demo-api", "Billing App"], "aynı adresli gruba eklenir")
ok(len(apis) == 2 and [p["name"] for p in apis[0]["projects"]] == ["legacy-web"], "eski gruba dokunulmaz")
apis = cm.place_project(ornek(), {"name": "x"}, "https://baska.ornek/api/dev")
ok(len(apis) == 3 and apis[2] == {"api_base": "https://baska.ornek/api/dev", "projects": [{"name": "x"}]}, "yeni adres yeni grup açar")

bas = ornek()
bas[0]["projects"].append({"name": "Billing App"})
apis = cm.move_project(copy.deepcopy(bas), 0, 1, CLAW)
ok(apis[0]["api_base"] == ESKI and [p["name"] for p in apis[0]["projects"]] == ["legacy-web"],
   "düzenlemede komşu kayıt eski adreste KALIR")
ok([p["name"] for p in apis[1]["projects"]] == ["demo-shop", "demo-api", "Billing App"], "taşınan proje claw grubuna geçer")
apis = cm.move_project(ornek(), 0, 0, CLAW)
ok(len(apis) == 1 and apis[0]["api_base"] == CLAW and [p["name"] for p in apis[0]["projects"]] == ["demo-shop", "demo-api", "legacy-web"],
   "tek projeli grup taşınınca boş grup silinir")
apis = cm.move_project(ornek(), 1, 0, CLAW)
ok(apis == ornek(), "adres değişmediyse hiçbir şey değişmez")

birlesik = cm.merge_same_base([
    {"api_base": CLAW, "projects": [{"name": "legacy-web"}, {"name": "Billing App"}]},
    {"api_base": CLAW, "projects": [{"name": "demo-shop"}]},
    {"api_base": ESKI, "projects": [{"name": "eski"}]},
])
ok(len(birlesik) == 2 and [p["name"] for p in birlesik[0]["projects"]] == ["legacy-web", "Billing App", "demo-shop"],
   "aynı adresli gruplar sırayı koruyarak birleşir")
ok(birlesik[1] == {"api_base": ESKI, "projects": [{"name": "eski"}]}, "farklı adresli grup ayrı kalır")
girdi = [{"api_base": CLAW, "projects": [{"name": "a"}]}, {"api_base": CLAW, "projects": [{"name": "b"}]}]
kopya = copy.deepcopy(girdi)
cm.merge_same_base(girdi)
ok(girdi == kopya, "birleştirme girdiyi değiştirmez")

print(f"\n{PASS} geçti, {FAIL} kaldı")
sys.exit(1 if FAIL else 0)
