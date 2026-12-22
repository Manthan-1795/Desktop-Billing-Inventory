import { useNavigate } from 'react-router-dom';
import { ArrowLeft, FileQuestion } from 'lucide-react';
import { Button, EmptyState } from '../components/ui';

export default function NotFoundPage() {
  const navigate = useNavigate();

  return (
    <div className="py-12">
      <EmptyState
        icon={FileQuestion}
        title="Page not found"
        description="The requested route does not exist in this desktop application."
        action={
          <Button size="sm" onClick={() => navigate('/')}>
            <ArrowLeft className="h-3.5 w-3.5" />
            Back to Dashboard
          </Button>
        }
      />
    </div>
  );
}
