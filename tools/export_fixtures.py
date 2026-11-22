"""Эталоны из Python-версии для проверки переноса на PHP (запускать из корня проекта).

    .venv/Scripts/python.exe tools/export_fixtures.py

Пишет в tests/fixtures/:
  scoring.json     — 200 наборов ответов → IQ, погрешность, процентиль, разбивка, уровень, выводы
  calibration.json — ожидаемая доля решивших, обратная задача, сводка и калибровка по синтетическим ответам
  questions.json   — 10 полных тестов из генератора (структура заданий для генератора и разбора)
"""
import json
import random
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

from app import calibrate, scoring  # noqa: E402
from app.generator import build_test  # noqa: E402

OUT = Path(__file__).resolve().parents[1] / "tests" / "fixtures"
rng = random.Random(20261122)


def minimal(q: dict) -> dict:
    """Только поля, нужные подсчёту: экономим размер эталонов."""
    return {"id": q["id"], "cat": q["cat"], "difficulty": q["difficulty"], "kind": q["kind"],
            "options": len(q["options"]), "correct": q["correct"]}


def answers_for(questions: list[dict], skill: float) -> dict:
    """Ответы участника с уровнем skill: чем выше, тем чаще верно; иногда — пропуск."""
    out = {}
    for q in questions:
        r = rng.random()
        if r < 0.03:
            continue  # пропуск считается неверным
        if r < skill:
            out[q["id"]] = q["correct"]
        else:
            out[q["id"]] = rng.choice([i for i in range(len(q["options"])) if i != q["correct"]])
    return out


def scoring_cases() -> list[dict]:
    cases = []
    for n in range(200):
        questions = build_test(rng.getrandbits(64))
        skill = [0.0, 1.0, 0.5][n] if n < 3 else rng.random()
        answers = answers_for(questions, skill)
        calibrated = None
        if n % 4 == 0:  # каждая четвёртая — с откалиброванными сложностями части типов
            calibrated = {q["kind"]: round(rng.uniform(-3, 3), 3) for q in questions if rng.random() < 0.5}
        result = scoring.score(questions, answers, calibrated)
        theta, spread = scoring.estimate(questions, answers, calibrated)
        duration = rng.choice([150, 280, 600, 1200, 2400])
        cases.append({
            "questions": [minimal(q) for q in questions],
            "answers": answers,
            "calibrated": calibrated,
            "theta": theta,
            "spread": spread,
            "result": result,
            "level": scoring.level_for(result["iq"]),
            "duration_sec": duration,
            "insights": scoring.insights(result["breakdown"], duration, len(questions)),
        })
    return cases


def calibration_cases() -> dict:
    sessions = []
    for _ in range(120):
        questions = build_test(rng.getrandbits(64))
        sessions.append(([minimal(q) | {"options": [{}] * minimal(q)["options"]} for q in questions],
                         answers_for(questions, rng.random())))
    stats = calibrate.collect(sessions)
    return {
        "constants": {"min_responses": calibrate.MIN_RESPONSES, "prior_weight": calibrate.PRIOR_WEIGHT,
                      "min_seconds": calibrate.MIN_SECONDS, "limit": calibrate.LIMIT},
        "expected_pass_rate": [{"b": b, "guess": g, "rate": calibrate.expected_pass_rate(b, g)}
                               for b in (-3.5, -2, -1, 0, 0.7, 1, 2, 3.5) for g in (0.16666666666666666, 0.2, 0.25)],
        "difficulty_from_pass_rate": [{"rate": r, "guess": g, "b": calibrate.difficulty_from_pass_rate(r, g)}
                                      for r in (0.05, 0.2, 0.35, 0.5, 0.65, 0.8, 0.95, 1.0) for g in (0.16666666666666666, 0.2)],
        "sessions": [{"questions": [{k: v for k, v in q.items() if k != "options"} | {"options": len(q["options"])}
                                    for q in qs], "answers": a} for qs, a in sessions],
        "stats": stats,
        "calibrated": calibrate.calibrate(stats),
    }


def main() -> None:
    OUT.mkdir(parents=True, exist_ok=True)
    dump = lambda name, data: (OUT / name).write_text(  # noqa: E731
        json.dumps(data, ensure_ascii=False, separators=(",", ":")), encoding="utf-8")
    dump("scoring.json", {"percentiles": {str(iq): scoring.percentile_of(iq) for iq in range(40, 161)},
                          "cases": scoring_cases()})
    dump("calibration.json", calibration_cases())
    tests = [build_test(rng.getrandbits(64)) for _ in range(10)]
    dump("questions.json", {"tests": tests,
                            "review": scoring.review(tests[0], answers_for(tests[0], 0.6))})
    for f in sorted(OUT.glob("*.json")):
        print(f"{f.name}: {f.stat().st_size // 1024} КБ")


if __name__ == "__main__":
    main()
