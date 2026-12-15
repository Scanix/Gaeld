"""Create test identities for the managed installer's X25519 backup format."""
import subprocess


def generate_age_identity(path):
    help_text = subprocess.run(
        ['age-keygen', '--help'], check=True, text=True,
        stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
    ).stdout
    # age 1.4 defaults to a hybrid key. Older releases predate the -pq flag.
    options = ['-pq=false'] if '-pq' in help_text else []
    subprocess.run(['age-keygen', *options, '-o', str(path)], check=True, capture_output=True)
