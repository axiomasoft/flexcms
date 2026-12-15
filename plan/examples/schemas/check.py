"""Проверка текстовых контрактов W1 без загрузки схем по сети и запуска продукта."""

import hashlib
import json
import re
from copy import deepcopy
from datetime import datetime, timedelta
from functools import lru_cache
from importlib.metadata import version
from pathlib import Path

from jsonschema import Draft202012Validator as Validator, FormatChecker

HERE = Path(__file__).resolve().parent
PLAN = HERE.parents[1]
JOURNEYS = PLAN / "product-launch/wave1/examples"
VECTORS = HERE.parent / "golden-vectors"
OPENAPI = PLAN / "specs/contracts/openapi.v1.json"
DIALECT = "https://json-schema.org/draft/2020-12/schema"
FORMATS = FormatChecker()
REFS = set()
COUNTS = {"ok": 0, "rejected": 0}


def require(condition, label):
    if not condition:
        raise ValueError(label)


def distinct(pairs):
    require(len(pairs) == len(dict(pairs)), "Повтор поля JSON")
    return dict(pairs)


def parse(text):
    return json.loads(text, object_pairs_hook=distinct)


@lru_cache(maxsize=None)
def read(path):
    return parse(path.read_text(encoding="utf-8"))


@FORMATS.checks("date-time", raises=ValueError)
def timestamp(value):
    if isinstance(value, str):
        datetime.fromisoformat(value.replace("Z", "+00:00"))
    return True


def expand(node, source, stack=()):
    """Разрешить только локальные ссылки из комплекта, сохранив соседние ограничения."""
    if isinstance(node, list):
        return [expand(v, source, stack) for v in node]
    if not isinstance(node, dict):
        return node
    result = {k: expand(v, source, stack) for k, v in node.items() if k != "$ref"}
    if "$ref" not in node:
        return result
    ref = node["$ref"]
    name, _, fragment = ref.partition("#")
    require(":" not in name and not name.startswith("/"), f"Внешняя ссылка {ref}")
    target = (source.parent / name).resolve() if name else source
    require(target == OPENAPI or (target.parent == HERE and target.suffix == ".json"),
            f"Ссылка вне набора {target}")
    identity = (target, fragment)
    require(identity not in stack, f"Непредусмотренный цикл {identity}")
    REFS.add((source, ref))
    value = read(target)
    if fragment:
        require(fragment.startswith("/"), f"Неподдерживаемый фрагмент {ref}")
        for part in fragment[1:].split("/"):
            value = value[part.replace("~1", "/").replace("~0", "~")]
    bound = expand(value, target, stack + (identity,))
    if result:
        require("allOf" not in result, "Конфликт при локальном разворачивании")
        return {"allOf": [bound], **result}
    return bound


def expect(label, schema, value, valid=True):
    error = next(Validator(schema, format_checker=FORMATS).iter_errors(value), None)
    if valid and error is not None:
        raise ValueError(f"{label} {error.json_path} {error.message}")
    if not valid and error is None:
        raise ValueError(f"{label} Ошибка данных осталась незамеченной")
    COUNTS["ok" if valid else "rejected"] += 1


def vector(number, name):
    return read(VECTORS / f"J{number}" / f"{name}.json")


def inline(number):
    md = (JOURNEYS / f"J{number}.md").read_text(encoding="utf-8")
    return [parse(block) for block in re.findall(r"^```json\n(.*?)\n```", md, re.M | re.S)]


def fingerprint(obj):
    encoded = json.dumps(obj, ensure_ascii=False, sort_keys=True, separators=(",", ":"))
    return hashlib.sha256(encoded.encode()).hexdigest()


def closed_refs(page):
    refs = {ref for block in page["blocks"] if block["status"] == "ok"
            for ref in block.get("data", {}).get("refs", [])}
    if refs != set(page["entities"]):
        return False
    for key in refs:
        row = page["entities"][key]
        if key.startswith("offer:") and key != "offer:" + row["variantId"]:
            return False
        if key.startswith("point:") and key != "point:" + row["id"]:
            return False
    return True


def verify_contracts():
    schemas = {}
    for path in sorted(HERE.glob("*.json")):
        doc = read(path)
        require(doc.get("$schema") == DIALECT, f"Диалект {path}")
        Validator.check_schema(doc)
        schemas[path.stem] = expand(doc, path)
        Validator.check_schema(schemas[path.stem])

    api = expand(read(OPENAPI), OPENAPI)
    require(api["openapi"] == "3.1.0" and api["jsonSchemaDialect"] == DIALECT, "OpenAPI")
    require(api["info"]["title"] and api["info"]["version"] == "0.1.0", "Описание выпуска")
    for header in api["components"]["headers"].values():
        Validator.check_schema(header["schema"])
    declared = api["components"]["schemas"].values()
    require(len(declared) == len(schemas) - 1 and
            all(v in declared for k, v in schemas.items() if k != "event"),
            "В публичном API нужны схемы C6 и C7, кроме отдельного события")
    cases = {
        "/page": ("ResolvePage", None, "200", "page"),
        "/offers": ("ListOffers", None, "200", "offer-list"),
        "/carts": ("CreateCart", "create-cart", "201", "cart"),
        "/carts/{cartId}/quantity": ("SetQuantity", "quantity", "200", "cart"),
        "/carts/{cartId}/pickup": ("SelectPickup", "pickup", "200", "cart"),
        "/carts/{cartId}/quotes": ("QuoteCart", "quote-input", "201", "quote"),
        "/orders": ("PlaceOrder", "confirm", "201", "placement"),
        "/orders/{orderId}": ("ReadOrder", None, "200", "order"),
    }
    require(set(api["paths"]) == {"/api/v1" + key for key in cases}, "Состав путей")
    for path, (name, body, status, result) in cases.items():
        route = api["paths"]["/api/v1" + path]
        method = "post" if body else "get"
        require(set(route) == {method}, f"Метод {path}")
        op = route[method]
        require(op["operationId"] == name, f"Операция {path}")
        require(set(op["tags"]) <= {t["name"] for t in api["tags"]}, name)
        require(bool(op["security"]) == (name not in ("ResolvePage", "ListOffers")),
                f"Гостевой доступ {name}")
        for rule in op["security"]:
            require(rule and set(rule) <= set(api["components"]["securitySchemes"]), name)
        params = {(p["in"], p["name"]): p for p in op["parameters"]}
        require(len(params) == len(op["parameters"]), name)
        require({n for k, n in params if k == "path"} == set(re.findall(r"{(\w+)}", path)), path)
        expected_query = {"ResolvePage": {"path"}, "ListOffers": {"ids"}}.get(name, set())
        require({n for k, n in params if k == "query"} == expected_query, name)
        for (_, key), parameter in params.items():
            require(parameter["required"], key)
            Validator.check_schema(parameter["schema"])
            expect(key, parameter["schema"], parameter["example"])
        require((("header", "Idempotency-Key") in params) == bool(body), f"Ключ {name}")
        if body:
            req = op["requestBody"]
            require(req["required"] and req["content"]["application/json"]["schema"] == schemas[body],
                    f"Ввод {name}")
            require({"400", "403", "409", "422", "503"} <= set(op["responses"]), name)
        else:
            require("requestBody" not in op, name)
        success = op["responses"][status]
        require(success["content"]["application/json"]["schema"] == schemas[result],
                f"Результат {name}")
        for code, response in op["responses"].items():
            require(bool(response["description"]), name)
            require(response["headers"]["Cache-Control"]["schema"]["const"] == "private, no-store", name)
            if code == status:
                continue
            problem = response["content"]["application/problem+json"]["schema"]
            Validator.check_schema(problem)
            require(problem["allOf"][0] == schemas["problem"] and
                    problem["allOf"][1]["properties"]["status"]["const"] == int(code), code)
            if code == "503":
                require(response["headers"]["Retry-After"]["required"], name)
    key = api["components"]["parameters"]["RequestKey"]["schema"]
    expect("Ключ v7", key, vector(6, "confirm")["cartId"], False)
    ids = api["components"]["parameters"]["OfferIds"]["schema"]
    expect("24 ID", ids, ["v1"] * 24)
    expect("25 ID", ids, ["v1"] * 25, False)
    post = api["paths"]["/api/v1/orders"]["post"]
    require(post["responses"]["201"]["headers"]["Idempotent-Replayed"]["schema"]["const"] is True,
            "Заголовок подтверждённого повтора")
    for status in ("404", "409"):
        schema = post["responses"][status]["content"]["application/problem+json"]["schema"]
        expect(f"Код ответа {status}", schema, vector(6, "problem"), status == "409")
    return schemas


def verify_pages(schemas):
    offers, page, cms, repeated = inline(5)
    require(offers == repeated == vector(5, "offers"), "Два примера offers")
    require(page == vector(5, "page-g41") and cms == vector(5, "cms-block"), "Страница J5")
    expect("Выдача", schemas["offer-list"], offers)
    expect("Невидимый вариант", schemas["offer-list"], {"items": []})
    expect("Элемент", schemas["offer-item"], offers["items"][0])
    expect("Цена", schemas["money"], offers["items"][0]["price"])
    expect("Фрагмент CMS", schemas["block"], cms["block"])
    expect("Карта CMS", schemas["entities"], cms["entities"])
    updated = deepcopy(page)
    updated.update(revision="r9", generation="g43")
    updated["blocks"][1]["data"]["limit"] = 8
    require(updated == vector(5, "page-g43"), "Переход g41 → g43")
    require(offers["items"] == [updated["entities"]["offer:v1"]], "Сверка страницы и предложения")
    combined = deepcopy(page)
    combined["blocks"][1], combined["entities"] = cms["block"], cms["entities"]
    for case in (page, updated, combined):
        expect("Полная страница", schemas["page"], case)
        require(closed_refs(case), "Незамкнутая карта страницы")
    rendered = HERE.parent / "blocks/fixtures/expected"
    for name in ("page-g41", "page-g43", "page-g44-after-district", "store-g43",
                 "older-client-input", "optional-unavailable"):
        candidate = read(rendered / f"{name}.json")
        expect(name, schemas["page"], candidate)
        require(closed_refs(candidate), name)
    expect("Число вместо строки", schemas["offer-list"], vector(5, "invalid-number"), False)
    one = offers["items"][0]
    expect("Добавочное поле", schemas["offer-item"], {**one, "badge": "Хит"})
    expect("Ложный тип available", schemas["offer-item"], {**one, "available": "да"}, False)
    expect("Отсутствует валюта", schemas["money"], {"minor": "129900"}, False)
    for value in ("-1", "00", "12.0", "1\n", ""):
        expect("Неверные копейки", schemas["money"], {"minor": value, "currency": "RUB"}, False)
    expect("Пустой массив вместо карты", schemas["page"], {**page, "entities": []}, False)
    expect("Публичная себестоимость", schemas["offer-item"], {**one, "cost": "1"}, False)
    unavailable = deepcopy(read(rendered / "optional-unavailable.json"))
    unavailable["blocks"][1]["data"]["refs"] = ["point:info1"]
    expect("Неочищенная ссылка", schemas["page"], unavailable, False)
    other = deepcopy(updated)
    other["entities"]["offer:v1"]["available"] = False
    expect("Корректный тип при неверном факте", schemas["page"], other)
    require(other["entities"]["offer:v1"] != one, "Подмена доступности не замечена")
    wrong = {**page, "entities": {}}
    expect("Корректный тип карты", schemas["page"], wrong)
    require(not closed_refs(wrong), "Не обнаружена ссылка без сущности")


def verify_checkout(schemas):
    terms, head, confirm, placement, problem, event = inline(6)
    require(head == vector(6, "quote-head"), "Заголовок Q1")
    quote = {**head, "terms": terms}
    for name, value in (("terms", terms), ("quote", quote), ("confirm", confirm),
                        ("placement", placement), ("problem", problem), ("event", event)):
        require(value == vector(6, name), f"Вектор {name}")
        expect(name, schemas[name], value)

    markdown = (JOURNEYS / "J6.md").read_text(encoding="utf-8")
    inputs = re.findall(r"^\| `POST /api/v1/carts[^`]*` с `([^`]+)`", markdown, re.M)
    require(len(inputs) == 4, "Четыре команды J6 до подтверждения")
    for name, body in zip(("create-cart", "quantity", "pickup", "quote-input"), inputs):
        expect(name, schemas[name], parse(body))
    point = parse(inputs[2])["pickupRef"]
    expect("Пара пункта", schemas["pickup-ref"], point)
    single = [{"variantId": "v1", "quantity": 1}]
    for n, lines, pickup in ((1, [], None), (2, single, None), (3, single, point)):
        expect("Корзина", schemas["cart"], {
            "id": head["cartId"], "version": n, "lines": lines, "pickupRef": pickup,
        })
    current = {**placement["atAcceptance"], "order": "cancelled"}
    active = {"orderId": placement["orderId"], "testMode": True, "current": current,
              "accepted": {"placement": placement, "terms": terms}}
    expect("Текущая отмена", schemas["order"], active)
    expect("История без снимка", schemas["order"], {**active, "accepted": None})

    changed = vector(6, "changed-address")
    expect("Иной действующий адрес", schemas["terms"], changed)
    mismatch = vector(6, "reused-key-different-input")
    expect("Иная сумма с тем же ключом", schemas["confirm"], mismatch)
    require(mismatch["expectedTotal"] != confirm["expectedTotal"], "Одинаковое содержимое повтора")
    require(fingerprint(terms) == head["termsHash"] == confirm["termsHash"], "Отпечаток terms")
    require(fingerprint(changed) == "eda8ce47f957892ece4dc9a83fced6e7b2ddea675c93a43c8c293bdb8031f6a0"
            and fingerprint(changed) != head["termsHash"], "Контроль изменившегося адреса")
    require(all(head[field] == confirm[field] for field in ("cartId", "offerId", "cartVersion")),
            "Подмена области подтверждения")
    require(head["total"] == confirm["expectedTotal"] == placement["total"]
            and head["total"]["minor"] == terms["totals"]["totalMinor"]
            and head["total"]["currency"] == terms["currency"], "Суммы J6")
    require(terms["pickup"]["pickupRef"] == point and changed["totals"] == terms["totals"],
            "Точка и неизменная сумма")
    require(placement["orderId"] == event["orderId"] and placement["offerId"] == head["offerId"]
            and placement["cartVersion"] == head["cartVersion"] == 3, "Связь подтверждения")
    issued, accepted, expires = (datetime.fromisoformat(x.replace("Z", "+00:00"))
                                 for x in (head["issuedAt"], placement["acceptedAt"], head["expiresAt"]))
    require(issued <= accepted < expires and expires - issued == timedelta(minutes=15), "Срок Q1")
    expect("Неполная котировка", schemas["quote"], head, False)
    expect("Закрытая ссылка", schemas["quote"], {**quote, "execution_refs": {}}, False)
    expect("Непрозрачный хеш", schemas["confirm"], {**confirm, "termsHash": "1"}, False)
    expect("Подмена субъекта", schemas["confirm"], {**confirm, "subjectId": "s1"}, False)
    expect("Транспорт в теле", schemas["confirm"], {**confirm, "clientKey": "K1"}, False)
    expect("Количество ноль", schemas["quantity"], {**parse(inputs[1]), "quantity": 0})
    expect("Отрицательное количество", schemas["quantity"], {**parse(inputs[1]), "quantity": -1}, False)
    expect("Нет версии", schemas["quote-input"], {}, False)
    expect("Адрес от клиента", schemas["pickup"], {
        "expectedVersion": 2, "pickupRef": {**point, "address": "Подмена"},
    }, False)
    expect("Лишний вход", schemas["create-cart"], {"channel": "retail"}, False)
    expect("Смешаны статусы", schemas["placement"], {**placement, "atAcceptance": current}, False)
    expect("Лишние сведения", schemas["event"], {**event, "customer_ref": None}, False)
    expect("Реальная отправка", schemas["event"], {**event, "testMode": False}, False)
    expect("Противоречивый статус", schemas["problem"], {**problem, "status": 404}, False)
    expect("Неверная дата", schemas["placement"], {**placement, "acceptedAt": "2026-02-31T10:10:00Z"}, False)
    expect("Пустая карта недопустима в строках", schemas["terms"], {**terms, "lines": {}}, False)
    expect("Неверная валюта подтверждения", schemas["confirm"], {
        **confirm, "expectedTotal": {**confirm["expectedTotal"], "currency": "EUR"},
    }, False)
    expect("Лишняя цена во входе", schemas["confirm"], {
        **confirm, "expectedTotal": {**confirm["expectedTotal"], "other": "0"},
    }, False)


if __name__ == "__main__":
    bundle = verify_contracts()
    verify_pages(bundle)
    verify_checkout(bundle)
    print(f"jsonschema {version('jsonschema')} / схем {len(bundle)} / маршрутов 8 / "
          f"пар файл–ссылка {len(REFS)} / принято {COUNTS['ok']} / отклонено {COUNTS['rejected']}")

