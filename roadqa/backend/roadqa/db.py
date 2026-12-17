from __future__ import annotations
import json, os, sqlite3, time
from pathlib import Path

SCHEMA_VERSION = 1
MIGRATIONS = {1: """
CREATE TABLE projects(id INTEGER PRIMARY KEY, name TEXT NOT NULL UNIQUE, created_at REAL NOT NULL);
CREATE TABLE datasets(id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL REFERENCES projects(id),
  segments_name TEXT NOT NULL, schema_json TEXT, UNIQUE(project_id, segments_name));
CREATE TABLE samples(id INTEGER PRIMARY KEY, dataset_id INTEGER NOT NULL REFERENCES datasets(id),
  segments_uuid TEXT NOT NULL, name TEXT, remote_updated_at TEXT, UNIQUE(dataset_id, segments_uuid));
CREATE TABLE cached_annotations(id INTEGER PRIMARY KEY, sample_id INTEGER NOT NULL REFERENCES samples(id),
  ann_id TEXT NOT NULL, frame INTEGER, payload_json TEXT NOT NULL, content_hash TEXT NOT NULL,
  fetched_at REAL NOT NULL, UNIQUE(sample_id, ann_id, frame));
CREATE TABLE inspections(id INTEGER PRIMARY KEY, sample_id INTEGER REFERENCES samples(id), mode TEXT NOT NULL
  CHECK(mode IN ('continuous','final','adhoc')), ruleset_id TEXT NOT NULL, verdict TEXT NOT NULL,
  started_at REAL NOT NULL, summary_json TEXT NOT NULL);
CREATE TABLE findings(id INTEGER PRIMARY KEY, inspection_id INTEGER NOT NULL REFERENCES inspections(id),
  rule_id TEXT NOT NULL, severity TEXT NOT NULL CHECK(severity IN ('info','warning','error','critical')),
  status TEXT NOT NULL CHECK(status IN ('failed','warning','needs_review','unverified')),
  ann_id TEXT, category TEXT, message TEXT NOT NULL, evidence_json TEXT, source_ref TEXT);
CREATE TABLE correction_proposals(id INTEGER PRIMARY KEY, finding_id INTEGER REFERENCES findings(id),
  original_json TEXT NOT NULL, proposed_json TEXT NOT NULL, reason TEXT NOT NULL, confidence REAL,
  category TEXT NOT NULL, policy TEXT NOT NULL CHECK(policy IN ('safe_auto','human_approved','restricted')),
  approval_status TEXT NOT NULL DEFAULT 'pending', actor TEXT, created_at REAL NOT NULL,
  prev_version TEXT, new_version TEXT, rollback_json TEXT);
CREATE TABLE audit_log(id INTEGER PRIMARY KEY, ts REAL NOT NULL, actor TEXT NOT NULL, action TEXT NOT NULL, detail_json TEXT);
CREATE TABLE sync_history(id INTEGER PRIMARY KEY, ts REAL NOT NULL, dataset_id INTEGER, ok INTEGER NOT NULL, detail TEXT);
"""}


def connect(path: str | Path | None = None) -> sqlite3.Connection:
    database_path = Path(path) if path is not None else Path(os.getenv("ROADQA_DB_PATH", "roadqa.db"))
    if str(database_path) != ":memory:":
        database_path.parent.mkdir(parents=True, exist_ok=True)
    con = sqlite3.connect(str(database_path))
    con.execute("PRAGMA foreign_keys=ON")
    con.row_factory = sqlite3.Row
    migrate(con)
    return con


def migrate(con: sqlite3.Connection) -> None:
    cur = con.execute("PRAGMA user_version").fetchone()[0]
    for v in range(cur + 1, SCHEMA_VERSION + 1):
        con.executescript(MIGRATIONS[v])
        con.execute(f"PRAGMA user_version={v}")
    con.commit()


def save_inspection(con, report: dict, mode: str = "adhoc", sample_id: int | None = None) -> int:
    cur = con.execute(
        "INSERT INTO inspections(sample_id,mode,ruleset_id,verdict,started_at,summary_json) VALUES(?,?,?,?,?,?)",
        (sample_id, mode, report["ruleset_id"], report["verdict"], time.time(),
         json.dumps({k: v for k, v in report.items() if k != "findings"})))
    iid = cur.lastrowid
    con.executemany(
        "INSERT INTO findings(inspection_id,rule_id,severity,status,ann_id,category,message,evidence_json,source_ref) "
        "VALUES(?,?,?,?,?,?,?,?,?)",
        [(iid, f["rule_id"], f["severity"], f["status"], f["annotation_id"], f["category"],
          f["message"], json.dumps(f["evidence"]), f["source_ref"]) for f in report["findings"]])
    con.execute("INSERT INTO audit_log(ts,actor,action,detail_json) VALUES(?,?,?,?)",
                (time.time(), "system", "inspection_saved", json.dumps({"inspection_id": iid, "mode": mode})))
    con.commit()
    return iid


def create_correction_proposal(
    con: sqlite3.Connection,
    original: dict,
    proposed: dict,
    reason: str,
    actor: str,
    finding_id: int | None = None,
) -> int:
    if not reason.strip() or not actor.strip():
        raise ValueError("A correction reason and actor are required")
    if original == proposed:
        raise ValueError("The proposed correction must differ from the original")
    cur = con.execute(
        "INSERT INTO correction_proposals(finding_id,original_json,proposed_json,reason,category,policy,"
        "approval_status,actor,created_at) VALUES(?,?,?,?,?,?,?,?,?)",
        (finding_id, json.dumps(original), json.dumps(proposed), reason, "manual", "human_approved",
         "pending", actor, time.time()),
    )
    proposal_id = cur.lastrowid
    con.execute(
        "INSERT INTO audit_log(ts,actor,action,detail_json) VALUES(?,?,?,?)",
        (time.time(), actor, "correction_proposed",
         json.dumps({"proposal_id": proposal_id, "finding_id": finding_id})),
    )
    con.commit()
    return proposal_id


def approve_correction_proposal(con: sqlite3.Connection, proposal_id: int, actor: str) -> None:
    if not actor.strip():
        raise ValueError("An actor is required")
    cur = con.execute(
        "UPDATE correction_proposals SET approval_status='approved',actor=? "
        "WHERE id=? AND approval_status='pending'",
        (actor, proposal_id),
    )
    if cur.rowcount != 1:
        raise ValueError("Pending correction proposal was not found")
    con.execute(
        "INSERT INTO audit_log(ts,actor,action,detail_json) VALUES(?,?,?,?)",
        (time.time(), actor, "correction_approved", json.dumps({"proposal_id": proposal_id})),
    )
    con.commit()


def list_correction_proposals(con: sqlite3.Connection, limit: int = 50) -> list[dict]:
    if limit < 1 or limit > 100:
        raise ValueError("limit must be between 1 and 100")
    rows = con.execute(
        "SELECT id,finding_id,original_json,proposed_json,reason,approval_status,actor,created_at "
        "FROM correction_proposals ORDER BY created_at DESC,id DESC LIMIT ?",
        (limit,),
    ).fetchall()
    audit_rows = con.execute(
        "SELECT actor,action,detail_json FROM audit_log "
        "WHERE action IN ('correction_proposed','correction_approved') ORDER BY id"
    ).fetchall()
    audit_actors: dict[int, dict[str, str]] = {}
    for row in audit_rows:
        detail = json.loads(row["detail_json"])
        proposal_id = detail.get("proposal_id")
        if proposal_id is None:
            continue
        actors = audit_actors.setdefault(proposal_id, {})
        actor_key = "proposed_by" if row["action"] == "correction_proposed" else "approved_by"
        actors[actor_key] = row["actor"]
    return [
        {
            "id": row["id"],
            "finding_id": row["finding_id"],
            "original": json.loads(row["original_json"]),
            "proposed": json.loads(row["proposed_json"]),
            "reason": row["reason"],
            "approval_status": row["approval_status"],
            "actor": audit_actors.get(row["id"], {}).get("proposed_by", row["actor"]),
            "approved_by": audit_actors.get(row["id"], {}).get("approved_by"),
            "created_at": row["created_at"],
        }
        for row in rows
    ]
